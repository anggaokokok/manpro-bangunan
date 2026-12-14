<?php

namespace Tests\Feature\Notifications;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Notifications\Contracts\WhatsAppGateway;
use App\Domains\Notifications\Drivers\FakeWhatsAppGateway;
use App\Domains\Notifications\Mail\ApprovalSlaBreachedMail;
use App\Domains\Notifications\Mail\GuaranteeExpiringMail;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Services\NotificationScanService;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Models\ApprovalStep;
use Database\Seeders\RolesPermissionsSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Scan SLA approval dan jaminan (Task 5 Tahap 8): dedup per subjek +
 * penerima + kanal (+ payload expires_on untuk jaminan) membuat scan
 * berulang idempoten untuk notifikasi yang sudah sent; kegagalan
 * channel tercatat failed dan scan lanjut ke penerima berikutnya.
 */
class NotificationScanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_second_scan_does_not_resend_sent_notification(): void
    {
        // Review Focus 3b. Request Pending submitted_at 72 jam lalu (SLA test 48 jam),
        // role langkah 'Direksi' punya 1 user. Scan 1: sent=1. Scan 2 (asOf sama): sent=0, skipped>=1,
        // jumlah baris log sent tetap 1.
        // Fixture: submitted_by adalah user Direksi yang sama (satu-satunya
        // pemegang role langkah), sehingga himpunan penerima unik berjumlah 1.
        Mail::fake();
        config(['manpro.approval_sla_hours' => 48]);

        [$company, $branch, $project] = $this->scenario();
        $direksi = $this->userWithRole('Direksi', $company, $branch, [
            'email' => 'direksi@contoh.test',
        ]);
        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');
        $request = $this->approvalRequest($company, $branch, $project, $direksi, 'Direksi', '2026-06-12 12:00:00');

        $service = app(NotificationScanService::class);

        $first = $service->scanApprovalSla($asOf);
        $this->assertSame(['scanned' => 1, 'sent' => 1, 'skipped' => 0, 'failed' => 0], $first);
        Mail::assertQueued(
            ApprovalSlaBreachedMail::class,
            static fn (ApprovalSlaBreachedMail $mail): bool => $mail->hasTo('direksi@contoh.test')
                && $mail->subject === 'Pengingat SLA approval'
                && $mail->role === 'Direksi'
                && (int) $mail->request->getKey() === (int) $request->id,
        );
        Mail::assertQueuedCount(1);

        $sentRowsAfterFirst = NotificationLog::query()
            ->where('status', NotificationLog::STATUS_SENT)
            ->where('type', NotificationLog::TYPE_APPROVAL_SLA_BREACHED)
            ->count();
        $this->assertSame(1, $sentRowsAfterFirst);

        $second = $service->scanApprovalSla($asOf);
        $this->assertSame(0, $second['sent']);
        $this->assertGreaterThanOrEqual(1, $second['skipped']);
        $this->assertSame(0, $second['failed']);

        $sentRowsAfterSecond = NotificationLog::query()
            ->where('status', NotificationLog::STATUS_SENT)
            ->where('type', NotificationLog::TYPE_APPROVAL_SLA_BREACHED)
            ->count();
        $this->assertSame(1, $sentRowsAfterSecond);
        Mail::assertQueuedCount(1);
    }

    public function test_sla_scan_ignores_recent_and_decided_requests(): void
    {
        Mail::fake();
        config(['manpro.approval_sla_hours' => 48]);

        [$company, $branch, $project] = $this->scenario();
        $direksi = $this->userWithRole('Direksi', $company, $branch, [
            'email' => 'direksi@contoh.test',
        ]);
        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');

        // Baru diserahkan (1 jam) — belum lewat SLA.
        $this->approvalRequest($company, $branch, $project, $direksi, 'Direksi', '2026-06-15 11:00:00');
        // Sudah diputus (Approved/Rejected) — bukan Pending.
        $this->approvalRequest($company, $branch, $project, $direksi, 'Direksi', '2026-06-10 12:00:00', ApprovalRequest::STATUS_APPROVED);
        $this->approvalRequest($company, $branch, $project, $direksi, 'Direksi', '2026-06-10 12:00:00', ApprovalRequest::STATUS_REJECTED);

        $result = app(NotificationScanService::class)->scanApprovalSla($asOf);

        $this->assertSame(['scanned' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertSame(0, NotificationLog::query()->count());
        Mail::assertQueuedCount(0);
    }

    public function test_sla_threshold_boundary_is_inclusive(): void
    {
        Mail::fake();
        config(['manpro.approval_sla_hours' => 48]);

        [$company, $branch, $project] = $this->scenario();
        $direksi = $this->userWithRole('Direksi', $company, $branch, [
            'email' => 'direksi@contoh.test',
        ]);
        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');

        // Tepat submitted_at = asOf - 48 jam: batas inklusif (<=) terlewati.
        $this->approvalRequest($company, $branch, $project, $direksi, 'Direksi', '2026-06-13 12:00:00');

        $result = app(NotificationScanService::class)->scanApprovalSla($asOf);

        $this->assertSame(1, $result['scanned']);
        $this->assertSame(1, $result['sent']);
    }

    public function test_sla_scan_sends_to_submitter_and_role_holders_uniquely(): void
    {
        Mail::fake();
        config(['manpro.approval_sla_hours' => 48]);

        [$company, $branch, $project] = $this->scenario();
        $direksi = $this->userWithRole('Direksi', $company, $branch, [
            'email' => 'direksi@contoh.test',
        ]);
        $submitter = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => 'pengaju@contoh.test',
        ]);
        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');
        $this->approvalRequest($company, $branch, $project, $submitter, 'Direksi', '2026-06-12 12:00:00');

        // User Direksi nonaktif se-role tidak menerima.
        $this->userWithRole('Direksi', $company, $branch, [
            'email' => 'direksi-nonaktif@contoh.test',
            'is_active' => false,
        ]);

        $result = app(NotificationScanService::class)->scanApprovalSla($asOf);

        $this->assertSame(['scanned' => 1, 'sent' => 2, 'skipped' => 0, 'failed' => 0], $result);
        Mail::assertQueuedCount(2);
        Mail::assertQueued(
            ApprovalSlaBreachedMail::class,
            static fn (ApprovalSlaBreachedMail $mail): bool => $mail->hasTo('pengaju@contoh.test'),
        );
        Mail::assertQueued(
            ApprovalSlaBreachedMail::class,
            static fn (ApprovalSlaBreachedMail $mail): bool => $mail->hasTo('direksi@contoh.test'),
        );
    }

    public function test_guarantee_scan_types_expiring_soon_and_expired_by_status(): void
    {
        Mail::fake();

        [$company, $branch] = $this->scenario();
        $pm = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => 'pm@contoh.test',
            'is_active' => true,
        ]);
        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');

        // expires asOf+30 -> ExpiringSoon; asOf-1 -> Expired; asOf+31 -> Active (tidak terscan).
        $soon = $this->guarantee($company, $branch, $pm, '2026-07-15', 'PRJ-SOON');
        $expired = $this->guarantee($company, $branch, $pm, '2026-06-14', 'PRJ-EXP');
        $active = $this->guarantee($company, $branch, $pm, '2026-07-16', 'PRJ-ACT');

        $service = app(NotificationScanService::class);
        $result = $service->scanGuarantees($asOf);

        $this->assertSame(['scanned' => 2, 'sent' => 2, 'skipped' => 0, 'failed' => 0], $result);
        Mail::assertQueuedCount(2);
        Mail::assertQueued(
            GuaranteeExpiringMail::class,
            static fn (GuaranteeExpiringMail $mail): bool => $mail->hasTo('pm@contoh.test')
                && $mail->status === 'ExpiringSoon'
                && (int) $mail->guarantee->getKey() === (int) $soon->id,
        );
        Mail::assertQueued(
            GuaranteeExpiringMail::class,
            static fn (GuaranteeExpiringMail $mail): bool => $mail->status === 'Expired'
                && (int) $mail->guarantee->getKey() === (int) $expired->id,
        );

        $soonLog = NotificationLog::query()
            ->where('subject_type', ContractGuarantee::class)
            ->where('subject_id', $soon->id)
            ->firstOrFail();
        $this->assertSame(NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON, $soonLog->type);
        $this->assertSame('2026-07-15', $soonLog->payload['expires_on'] ?? null);

        $expiredLog = NotificationLog::query()
            ->where('subject_type', ContractGuarantee::class)
            ->where('subject_id', $expired->id)
            ->firstOrFail();
        $this->assertSame(NotificationLog::TYPE_GUARANTEE_EXPIRED, $expiredLog->type);

        // Jaminan Active (asOf+31) tidak terscan: tepat dua baris sent.
        $this->assertSame(2, NotificationLog::query()->count());
        $this->assertSame(
            0,
            NotificationLog::query()
                ->where('subject_type', ContractGuarantee::class)
                ->where('subject_id', $active->id)
                ->count(),
        );

        // Scan berulang dengan asOf dan expires_on sama: dedup, tidak kirim ulang.
        $second = $service->scanGuarantees($asOf);
        $this->assertSame(['scanned' => 2, 'sent' => 0, 'skipped' => 2, 'failed' => 0], $second);
        Mail::assertQueuedCount(2);

        // Episode baru: expires_on jaminan berubah (masih ExpiringSoon) ->
        // payload.expires_on berbeda sehingga pengiriman baru sah.
        $soon->forceFill(['expires_on' => '2026-07-14'])->save();
        $third = $service->scanGuarantees($asOf);
        $this->assertSame(1, $third['sent']);
        $this->assertSame(1, $third['skipped']);
        Mail::assertQueuedCount(3);
    }

    public function test_guarantee_scan_skips_when_project_manager_missing(): void
    {
        Mail::fake();

        [$company, $branch] = $this->scenario();
        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');

        // PM kosong: kolom project_manager_id NOT NULL pada schema, sehingga
        // ketiadaan penerima disimulasikan lewat proyek terarsip (soft-deleted)
        // — PM tidak dapat ditemukan oleh scan.
        $pmMissing = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => 'pm-hilang@contoh.test',
            'is_active' => true,
        ]);
        $missingGuarantee = $this->guarantee($company, $branch, $pmMissing, '2026-07-01', 'PRJ-MISS');
        $missingGuarantee->contract->project->delete();

        // PM nonaktif.
        $pmInactive = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => 'pm-nonaktif@contoh.test',
            'is_active' => false,
        ]);
        $this->guarantee($company, $branch, $pmInactive, '2026-07-01', 'PRJ-INACT');

        // PM ber-email kosong.
        $pmNoEmail = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => '',
            'is_active' => true,
        ]);
        $this->guarantee($company, $branch, $pmNoEmail, '2026-07-01', 'PRJ-NOEM');

        $result = app(NotificationScanService::class)->scanGuarantees($asOf);

        $this->assertSame(['scanned' => 3, 'sent' => 0, 'skipped' => 3, 'failed' => 0], $result);
        $this->assertSame(0, NotificationLog::query()->count());
        Mail::assertQueuedCount(0);
    }

    public function test_whatsapp_sla_sent_only_for_configured_role_phones(): void
    {
        Mail::fake();
        config([
            'manpro.approval_sla_hours' => 48,
            'manpro.whatsapp_sla_phones' => [],
        ]);

        $fake = new FakeWhatsAppGateway;
        app()->instance(WhatsAppGateway::class, $fake);

        [$company, $branch, $project] = $this->scenario();
        $direksi = $this->userWithRole('Direksi', $company, $branch, [
            'email' => 'direksi@contoh.test',
        ]);
        $keuangan = $this->userWithRole('Keuangan', $company, $branch, [
            'email' => 'keuangan@contoh.test',
        ]);
        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');
        $direksiRequest = $this->approvalRequest($company, $branch, $project, $direksi, 'Direksi', '2026-06-12 12:00:00');
        $this->approvalRequest($company, $branch, $project, $keuangan, 'Keuangan', '2026-06-12 12:00:00');

        $service = app(NotificationScanService::class);

        // Tanpa peta telepon: tidak ada WA sama sekali (email tetap jalan).
        $withoutPhones = $service->scanApprovalSla($asOf);
        $this->assertSame([], $fake->sent);
        $this->assertSame(2, $withoutPhones['sent']);

        // Hanya role Direksi yang dipetakan yang menerima WA.
        config(['manpro.whatsapp_sla_phones' => ['Direksi' => '081234567890']]);

        $withPhones = $service->scanApprovalSla($asOf);
        $this->assertSame(1, $withPhones['sent']);
        $this->assertSame(2, $withPhones['skipped']);
        $this->assertCount(1, $fake->sent);
        $this->assertSame('081234567890', $fake->sent[0]['to']);
        $this->assertStringContainsString('Pengingat SLA', $fake->sent[0]['message']);
        $this->assertStringContainsString((string) $direksiRequest->id, $fake->sent[0]['message']);

        $this->assertDatabaseHas('notification_logs', [
            'channel' => NotificationLog::CHANNEL_WHATSAPP,
            'status' => NotificationLog::STATUS_SENT,
            'recipient' => '081234567890',
            'subject_type' => ApprovalRequest::class,
            'subject_id' => $direksiRequest->id,
        ]);

        // Scan berikutnya: WA ter-dedup sama seperti email.
        $third = $service->scanApprovalSla($asOf);
        $this->assertSame(0, $third['sent']);
        $this->assertCount(1, $fake->sent);
    }

    public function test_scan_command_prints_counts_and_returns_success(): void
    {
        Mail::fake();
        config(['manpro.approval_sla_hours' => 48]);

        [$company, $branch, $project] = $this->scenario();
        $direksi = $this->userWithRole('Direksi', $company, $branch, [
            'email' => 'direksi@contoh.test',
        ]);
        $pm = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => 'pm@contoh.test',
            'is_active' => true,
        ]);
        $this->approvalRequest($company, $branch, $project, $direksi, 'Direksi', '2026-06-12 12:00:00');
        $this->guarantee($company, $branch, $pm, '2026-07-01', 'PRJ-CMD');

        $exitCode = Artisan::call('manpro:scan-notifications', ['--as-of' => '2026-06-15 12:00:00']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('sent=1', $output);
        $this->assertSame(2, NotificationLog::query()->where('status', NotificationLog::STATUS_SENT)->count());
    }

    /**
     * @return array{Company, Branch, Project}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'NTF']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'code' => 'PRJ-SLA',
            'currency_code' => 'IDR',
        ]);

        return [$company, $branch, $project];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function userWithRole(string $role, Company $company, Branch $branch, array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ], $overrides));
        $user->assignRole($role);

        return $user;
    }

    private function approvalRequest(
        Company $company,
        Branch $branch,
        Project $project,
        User $submittedBy,
        string $roleName,
        string $submittedAt,
        string $status = ApprovalRequest::STATUS_PENDING,
    ): ApprovalRequest {
        $request = ApprovalRequest::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'subject_type' => Project::class,
            'subject_id' => $project->id,
            'subject_key' => 'project_sla_fixture',
            'submitted_by' => $submittedBy->id,
            'status' => $status,
            'submitted_at' => $submittedAt,
        ]);

        ApprovalStep::create([
            'approval_request_id' => $request->id,
            'step_order' => 1,
            'role_name' => $roleName,
            'label' => $roleName,
            'status' => ApprovalStep::STATUS_PENDING,
        ]);

        return $request;
    }

    private function guarantee(Company $company, Branch $branch, User $pm, string $expiresOn, string $projectCode): ContractGuarantee
    {
        $project = Project::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'code' => $projectCode,
            'project_manager_id' => $pm->id,
            'currency_code' => 'IDR',
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
        ]);

        return ContractGuarantee::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'contract_id' => $contract->id,
            'expires_on' => $expiresOn,
        ]);
    }
}
