<?php

namespace Tests\Feature\Platform;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Models\ApprovalStep;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Guard pengajuan ganda pada titik otoritatif ApprovalService::submit
 * (Task 8 Tahap 8): submit kedua untuk subjek yang sama selalu
 * ditolak APPROVAL_ALREADY_PENDING dengan tepat satu request Pending
 * (dan satu set snapshot step), guard berlaku per-subjek (bukan
 * global), dan jalur shortcut Submitted milik InvoiceService
 * tertutup gerbang yang sama.
 *
 * Batas bukti: harness sqlite satu koneksi tidak dapat membuktikan
 * race dua koneksi sejati; bukti strukturalnya adalah pin urutan
 * kunci baris subjek SEBELUM pending-check pada test terakhir file
 * ini, ditambah perilaku sekuensial yang sudah ada tetap hijau.
 * Kunci baris `lockForUpdate` pada PostgreSQL adalah kunci baris
 * nyata yang menserialisasi dua submit konkuren pada baris subjek.
 */
class ApprovalSubmitGuardTest extends TestCase
{
    use RefreshDatabase;

    protected ApprovalService $approvalService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        $this->approvalService = app(ApprovalService::class);
    }

    public function test_second_submit_for_same_subject_is_rejected_with_single_pending(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        $request = $this->approvalService->submit(RabRevision::class, (int) $revision->id, 'rab_revision', (int) $actor->id);

        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->status);
        $this->assertSame(1, $this->pendingCountFor(RabRevision::class, (int) $revision->id));
        $this->assertSame(2, ApprovalStep::query()->where('approval_request_id', (int) $request->id)->count());

        $this->assertDomainCode(
            fn () => $this->approvalService->submit(RabRevision::class, (int) $revision->id, 'rab_revision', (int) $actor->id),
            'APPROVAL_ALREADY_PENDING',
        );

        // Tetap tepat satu Pending, satu request, dan satu set snapshot.
        $this->assertSame(1, $this->pendingCountFor(RabRevision::class, (int) $revision->id));
        $this->assertSame(1, ApprovalRequest::query()
            ->where('subject_type', RabRevision::class)
            ->where('subject_id', (int) $revision->id)
            ->count());
        $this->assertSame(2, ApprovalStep::query()->where('approval_request_id', (int) $request->id)->count());
    }

    public function test_invoice_submitted_shortcut_is_guarded_by_same_pending_gate(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $invoice = Invoice::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => Invoice::STATUS_SUBMITTED, 'submitted_by' => $actor->id, 'submitted_at' => now(),
        ]);
        app(ApprovalConfigService::class)->seedDefault('invoice', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        $this->approvalService->submit(Invoice::class, (int) $invoice->id, 'invoice', (int) $actor->id);
        $this->assertSame(1, $this->pendingCountFor(Invoice::class, (int) $invoice->id));

        $this->assertDomainCode(
            fn () => app(InvoiceService::class)->submitForApproval((int) $invoice->id, $actor),
            'APPROVAL_ALREADY_PENDING',
        );

        $this->assertSame(Invoice::STATUS_SUBMITTED, $invoice->fresh()->status);
        $this->assertSame(1, $this->pendingCountFor(Invoice::class, (int) $invoice->id));
    }

    public function test_pending_guard_is_per_subject_not_global(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        $first = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);
        $second = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);

        $this->approvalService->submit(RabRevision::class, (int) $first->id, 'rab_revision', (int) $actor->id);
        $this->approvalService->submit(RabRevision::class, (int) $second->id, 'rab_revision', (int) $actor->id);

        $this->assertSame(1, $this->pendingCountFor(RabRevision::class, (int) $first->id));
        $this->assertSame(1, $this->pendingCountFor(RabRevision::class, (int) $second->id));
        $this->assertSame(2, ApprovalRequest::query()
            ->where('subject_type', RabRevision::class)
            ->where('status', ApprovalRequest::STATUS_PENDING)
            ->count());
    }

    public function test_submit_locks_subject_row_before_pending_check(): void
    {
        // Pin struktural anti-phantom (bukti pengganti race dua koneksi
        // di harness sqlite): baris pertama closure transaksi submit
        // mengunci baris subjek, SEBELUM pending-check; helper-nya
        // memakai lockForUpdate pada record subjek existing.
        $source = file_get_contents(base_path('app/Domains/Platform/Approvals/Services/ApprovalService.php'));
        $this->assertNotFalse($source);

        $lockCall = strpos($source, '$this->lockApprovalSubjectRow($subjectType, $subjectId)');
        $pendingCheck = strpos($source, '$alreadyPending = ApprovalRequest::query()');

        $this->assertNotFalse($lockCall, 'submit() wajib memanggil lockApprovalSubjectRow di dalam transaksinya.');
        $this->assertNotFalse($pendingCheck);
        $this->assertLessThan($pendingCheck, $lockCall, 'Kunci baris subjek wajib mendahului pending-check.');

        $helperPosition = strpos($source, 'function lockApprovalSubjectRow');
        $this->assertNotFalse($helperPosition);
        $helperBody = substr($source, $helperPosition, 700);
        $this->assertStringContainsString('lockForUpdate()', $helperBody);
        $this->assertStringContainsString('withoutGlobalScopes()', $helperBody);
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $actor->assignRole('Pelaksanaan/Site');
        $this->useCompanyContext($actor);

        return [$company, $branch, $project, $actor];
    }

    private function pendingCountFor(string $subjectType, int $subjectId): int
    {
        return ApprovalRequest::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('status', ApprovalRequest::STATUS_PENDING)
            ->count();
    }

    private function assertDomainCode(callable $callback, string $code): void
    {
        try {
            $callback();
            $this->fail("Harus melempar DomainException {$code}.");
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }
}
