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
use App\Domains\Notifications\Drivers\HttpWhatsAppGateway;
use App\Domains\Notifications\Mail\GuaranteeExpiringMail;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Services\NotificationDispatcher;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Dispatcher notifikasi (Task 5 Tahap 8): kegagalan channel dicatat
 * sebagai log failed dan tidak pernah dilempar ke pemanggil bisnis;
 * kegagalan tulis log sendiri (bug pemanggil, mis. company tidak
 * dapat ditentukan) tetap meledak (ruling P-9/P-10).
 */
class NotificationDispatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_gateway_failure_is_logged_and_never_thrown(): void
    {
        // Review Focus 3a. FakeWhatsAppGateway->failNextWith('gateway down');
        // notifyWhatsApp(...) mengembalikan NotificationLog berstatus failed, TIDAK melempar,
        // dan pesan tercatat. Pemanggil bisnis contoh (transaksi dummy) tetap commit.
        [$company, $branch, $actor] = $this->scenario();
        $guarantee = $this->guarantee($company, $branch, $actor);

        $fake = new FakeWhatsAppGateway;
        $fake->failNextWith('gateway down');
        app()->instance(WhatsAppGateway::class, $fake);

        $log = null;
        $dummyBranchId = null;

        // Transaksi bisnis dummy: baris dummy dan log failed sama-sama
        // commit; kegagalan gateway tidak menggagalkan transaksi pemicu.
        DB::transaction(function () use (&$log, &$dummyBranchId, $company, $guarantee): void {
            $dummyBranchId = Branch::factory()->create([
                'company_id' => $company->id,
                'code' => 'DUM',
            ])->id;

            $log = app(NotificationDispatcher::class)->notifyWhatsApp(
                NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
                '0812000111222',
                'Pesan uji gateway',
                $guarantee,
                ['expires_on' => '2026-07-15'],
                null,
            );
        });

        $this->assertInstanceOf(NotificationLog::class, $log);
        $this->assertSame(NotificationLog::STATUS_FAILED, $log->status);
        $this->assertSame('gateway down', $log->error_message);
        $this->assertNull($log->sent_at);
        $this->assertSame([], $fake->sent);
        $this->assertDatabaseHas('notification_logs', [
            'id' => $log->id,
            'status' => NotificationLog::STATUS_FAILED,
            'channel' => NotificationLog::CHANNEL_WHATSAPP,
            'recipient' => '0812000111222',
        ]);
        $this->assertDatabaseHas('branches', [
            'id' => $dummyBranchId,
            'company_id' => $company->id,
        ]);
    }

    public function test_http_gateway_posts_to_configured_base_with_token(): void
    {
        Http::fake([
            'https://placeholder.invalid/*' => Http::sequence()
                ->push(['ok' => true], 200)
                ->push(['error' => 'boom'], 500),
        ]);
        config([
            'services.whatsapp.base_url' => 'https://placeholder.invalid',
            'services.whatsapp.token' => 'placeholder-token',
            'services.whatsapp.timeout' => 10,
        ]);

        [$company, $branch, $actor] = $this->scenario();
        $guarantee = $this->guarantee($company, $branch, $actor);
        app()->instance(WhatsAppGateway::class, app(HttpWhatsAppGateway::class));

        $dispatcher = app(NotificationDispatcher::class);

        $sent = $dispatcher->notifyWhatsApp(
            NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
            '0812000111222',
            'pesan satu',
            $guarantee,
            ['expires_on' => '2026-07-15'],
            null,
        );

        $this->assertSame(NotificationLog::STATUS_SENT, $sent->status);
        $this->assertNotNull($sent->sent_at);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://placeholder.invalid/messages'
            && $request->hasHeader('Authorization', 'Bearer placeholder-token')
            && $request['to'] === '0812000111222'
            && $request['message'] === 'pesan satu');

        // Respons non-2xx: gateway melempar DomainException dan
        // dispatcher mencatatnya sebagai log failed (tidak dilempar).
        $failed = $dispatcher->notifyWhatsApp(
            NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
            '0812000111222',
            'pesan dua',
            $guarantee,
            ['expires_on' => '2026-07-15'],
            null,
        );

        $this->assertSame(NotificationLog::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('WHATSAPP_SEND_FAILED', (string) $failed->error_message);
        Http::assertSentCount(2);
    }

    public function test_email_channel_uses_queued_mailable_and_fakes(): void
    {
        Mail::fake();

        [$company, $branch, $actor] = $this->scenario();
        $pm = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => 'pm@contoh.test',
            'is_active' => true,
        ]);
        $guarantee = $this->guarantee($company, $branch, $pm);

        // Mailable dibiarkan selalu ShouldQueue mengikuti env
        // (phpunit sync); Mail::fake mencatatnya sebagai queued.
        $this->assertInstanceOf(ShouldQueue::class, new GuaranteeExpiringMail($guarantee, 'ExpiringSoon'));

        $log = app(NotificationDispatcher::class)->notifyEmailToUser(
            NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
            $pm,
            'Pesan jaminan',
            $guarantee,
            ['expires_on' => '2026-07-15', 'guarantee_status' => 'ExpiringSoon'],
            $actor->id,
        );

        $this->assertSame(NotificationLog::STATUS_SENT, $log->status);
        $this->assertNotNull($log->sent_at);
        $this->assertSame((int) $company->id, (int) $log->company_id);
        $this->assertSame((int) $actor->id, (int) $log->actor_id);
        Mail::assertQueued(
            GuaranteeExpiringMail::class,
            static fn (GuaranteeExpiringMail $mail): bool => $mail->hasTo('pm@contoh.test')
                && $mail->subject === 'Peringatan jaminan kontrak'
                && (int) $mail->guarantee->getKey() === (int) $guarantee->id
                && $mail->status === 'ExpiringSoon',
        );
        Mail::assertQueuedCount(1);
    }

    public function test_empty_recipient_is_logged_skipped_without_channel_call(): void
    {
        Mail::fake();

        [$company, $branch, $actor] = $this->scenario();
        $guarantee = $this->guarantee($company, $branch, $actor);

        $fake = new FakeWhatsAppGateway;
        app()->instance(WhatsAppGateway::class, $fake);

        $dispatcher = app(NotificationDispatcher::class);

        $waLog = $dispatcher->notifyWhatsApp(
            NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
            '',
            'tidak akan terkirim',
            $guarantee,
            ['expires_on' => '2026-07-15'],
            null,
        );
        $this->assertSame(NotificationLog::STATUS_SKIPPED, $waLog->status);
        $this->assertNull($waLog->sent_at);
        $this->assertSame([], $fake->sent);

        $tanpaEmail = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'email' => '',
        ]);
        $emailLog = $dispatcher->notifyEmailToUser(
            NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
            $tanpaEmail,
            'tidak akan terkirim',
            $guarantee,
            ['expires_on' => '2026-07-15'],
            null,
        );
        $this->assertSame(NotificationLog::STATUS_SKIPPED, $emailLog->status);
        Mail::assertQueuedCount(0);
        $this->assertSame('', $waLog->recipient);
        $this->assertSame('', $emailLog->recipient);
    }

    public function test_company_derived_from_subject_not_ambient_context(): void
    {
        [$company, $branch, $actor] = $this->scenario();
        $guarantee = $this->guarantee($company, $branch, $actor);

        // Konteks ambient menunjuk company LAIN: log tetap mengikuti
        // company subjek pemicu (ruling P-9), bukan konteks ambient.
        $otherCompany = Company::factory()->create(['code' => 'OTH']);
        $otherActor = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null]);
        $this->useCompanyContext($otherActor);

        $fake = new FakeWhatsAppGateway;
        app()->instance(WhatsAppGateway::class, $fake);

        $log = app(NotificationDispatcher::class)->notifyWhatsApp(
            NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
            '0812000111222',
            'pesan',
            $guarantee,
            ['expires_on' => '2026-07-15'],
            null,
        );

        $this->assertSame((int) $company->id, (int) $log->company_id);
        $this->assertSame((int) $branch->id, (int) $log->branch_id);
        $this->assertSame(ContractGuarantee::class, $log->subject_type);
        $this->assertSame((int) $guarantee->id, (int) $log->subject_id);
    }

    public function test_company_derived_from_actor_when_subject_missing(): void
    {
        [$company, $branch, $actor] = $this->scenario();

        $fake = new FakeWhatsAppGateway;
        app()->instance(WhatsAppGateway::class, $fake);

        $log = app(NotificationDispatcher::class)->notifyWhatsApp(
            NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
            '0812000111222',
            'pesan',
            null,
            [],
            (int) $actor->id,
        );

        $this->assertSame(NotificationLog::STATUS_SENT, $log->status);
        $this->assertSame((int) $company->id, (int) $log->company_id);
        $this->assertSame((int) $branch->id, (int) $log->branch_id);
        $this->assertNull($log->subject_type);
        $this->assertNull($log->subject_id);
        $this->assertSame([['to' => '0812000111222', 'message' => 'pesan']], $fake->sent);
    }

    public function test_missing_company_everywhere_throws_instead_of_swallowing(): void
    {
        // Tanpa subjek, tanpa aktor, tanpa payload company_id, dan
        // tanpa konteks ambient: kegagalan tulis log adalah bug
        // pemanggil dan TIDAK ditelan diam-diam (ruling P-10).
        app(CompanyContext::class)->set(null, null, null);

        $fake = new FakeWhatsAppGateway;
        app()->instance(WhatsAppGateway::class, $fake);

        try {
            app(NotificationDispatcher::class)->notifyWhatsApp(
                NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON,
                '0812000111222',
                'pesan',
                null,
                [],
                null,
            );
            $this->fail('Dispatcher seharusnya melempar DomainException bila company tidak dapat ditentukan.');
        } catch (DomainException $exception) {
            $this->assertSame('NOTIFICATION_COMPANY_REQUIRED', $exception->getMessage());
        }

        $this->assertSame(0, NotificationLog::query()->count());
    }

    /**
     * @return array{Company, Branch, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'NTF']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $actor = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);

        return [$company, $branch, $actor];
    }

    private function guarantee(Company $company, Branch $branch, User $projectManager): ContractGuarantee
    {
        $project = Project::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'code' => 'PRJ-'.strtoupper(fake()->unique()->lexify('???')),
            'project_manager_id' => $projectManager->id,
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
            'expires_on' => '2026-07-15',
        ]);
    }
}
