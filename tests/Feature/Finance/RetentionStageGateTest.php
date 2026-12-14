<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetentionStageGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_stage_cap_rejects_release_above_schedule_percent(): void
    {
        // Review Focus 4a. Kontrak value 10000000.00, jadwal [{PHO, 2.00, []},
        // {FHO, 3.00, []}], tertahan 500000.00, PHO factory tercatat
        // 2026-05-01. Lepas PHO 200000.00 -> lolos tepat cap (2% x value).
        // Lepas PHO 0.01 berikutnya -> RETENTION_RELEASE_STAGE_CAP_EXCEEDED,
        // nol tulisan kas baru.
        [$company, $branch, $project, $contract, $actor] = $this->scenario('10000000.00', [
            ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
            ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');
        $this->handover($company, $branch, $project, $actor, ProjectHandover::TYPE_PHO, '2026-05-01');

        $service = app(FinancialTransactionService::class);
        $txn = $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '200000.00', 'retention_stage' => 'PHO',
        ], $actor);
        $this->assertSame('200000.00', $txn->amount_project_currency);
        $this->assertSame(1, $this->releaseCount());

        $this->assertDomainCode(fn () => $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-11', 'amount' => '0.01', 'retention_stage' => 'PHO',
        ], $actor), 'RETENTION_RELEASE_STAGE_CAP_EXCEEDED');
        $this->assertSame(1, $this->releaseCount());
    }

    public function test_historical_release_over_cap_is_preserved_but_counts_toward_cap(): void
    {
        // Review Focus 4b (grandfather). Baris retention_release PHO historis
        // 250000.00 dibuat langsung (factory) melebihi cap 200000.00. Membaca
        // baris itu tidak pernah melempar; release BARU 1.00 ditolak
        // STAGE_CAP_EXCEEDED (historis terhitung sebagai konsumsi); baris
        // historis tetap utuh amount_project_currency-nya.
        [$company, $branch, $project, $contract, $actor] = $this->scenario('10000000.00', [
            ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
            ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');
        $this->handover($company, $branch, $project, $actor, ProjectHandover::TYPE_PHO, '2026-05-01');

        $historical = FinancialTransaction::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_RETENTION_RELEASE,
            'transaction_date' => '2026-04-10', 'amount' => '250000.00', 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => '250000.00',
            'contract_id' => $contract->id, 'retention_stage' => 'PHO', 'recorded_by' => $actor->id,
        ]);

        $this->assertSame('250000.00', $historical->fresh()->amount_project_currency);

        $this->assertDomainCode(fn () => app(FinancialTransactionService::class)->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '1.00', 'retention_stage' => 'PHO',
        ], $actor), 'RETENTION_RELEASE_STAGE_CAP_EXCEEDED');

        $this->assertSame(1, $this->releaseCount());
        $this->assertSame('250000.00', $historical->fresh()->amount_project_currency);
        $this->assertSame('250000.00', $historical->fresh()->amount);
    }

    public function test_release_stage_pho_before_handover_date_is_rejected(): void
    {
        // Tanpa catatan PHO sama sekali -> HANDOVER_NOT_RECORDED; PHO tercatat
        // 2026-05-01 tetapi pelepasan bertanggal 2026-04-30 -> kode sama;
        // pelepasan tepat pada tanggal PHO lolos. Jalur FHO simetris.
        [$company, $branch, $project, $contract, $actor] = $this->scenario('100000000.00', [
            ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
            ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');
        $service = app(FinancialTransactionService::class);

        $this->assertDomainCode(fn () => $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'PHO',
        ], $actor), 'HANDOVER_NOT_RECORDED');

        $this->handover($company, $branch, $project, $actor, ProjectHandover::TYPE_PHO, '2026-05-01');

        $this->assertDomainCode(fn () => $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-04-30', 'amount' => '100000.00', 'retention_stage' => 'PHO',
        ], $actor), 'HANDOVER_NOT_RECORDED');

        $this->assertDomainCode(fn () => $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-04-30', 'amount' => '100000.00', 'retention_stage' => 'FHO',
        ], $actor), 'HANDOVER_NOT_RECORDED');

        $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-01', 'amount' => '100000.00', 'retention_stage' => 'PHO',
        ], $actor);
        $this->assertSame(1, $this->releaseCount());
    }

    public function test_release_stage_with_conditions_requires_usable_minutes(): void
    {
        // Conditions tahap tidak kosong: catatan ada saja tidak cukup — BA
        // signed_minutes gate-usable (Submitted/Approved) wajib; Draft tidak
        // memenuhi, Submitted memenuhi.
        [$company, $branch, $project, $contract, $actor] = $this->scenario('100000000.00', [
            ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => ['Berita acara ditandatangani para pihak']],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');
        $pho = $this->handover($company, $branch, $project, $actor, ProjectHandover::TYPE_PHO, '2026-05-01');
        $service = app(FinancialTransactionService::class);
        $release = fn () => $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'PHO',
        ], $actor);

        $this->assertDomainCode($release, 'HANDOVER_MINUTES_REQUIRED');

        $draftMinutes = $this->minutes($company, $branch, $project, $actor, $pho, DocumentAttachment::STATUS_DRAFT);
        $this->assertDomainCode($release, 'HANDOVER_MINUTES_REQUIRED');

        $draftMinutes->forceFill([
            'status' => DocumentAttachment::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ])->saveQuietly();
        $release();
        $this->assertSame(1, $this->releaseCount());
    }

    public function test_invalid_schedule_percent_fails_closed_as_zero_cap(): void
    {
        // Persen jadwal tidak valid numerik / negatif / > 100 pada data
        // kontrak lama: fail-closed sebagai cap 0 (penolakan tahap itu),
        // bukan normalisasi karangan dan bukan exception bcmath mentah.
        [$company, $branch, $project, $contract, $actor] = $this->scenario('100000000.00', [
            ['stage' => 'PHO', 'percent' => 'tidak-valid', 'conditions' => []],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');
        $this->handover($company, $branch, $project, $actor, ProjectHandover::TYPE_PHO, '2026-05-01');
        $service = app(FinancialTransactionService::class);

        foreach (['tidak-valid', '-1.00', '150.00'] as $percent) {
            $contract->forceFill([
                'retention_release_schedule' => [
                    ['stage' => 'PHO', 'percent' => $percent, 'conditions' => []],
                ],
            ])->saveQuietly();

            $this->assertDomainCode(fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'PHO',
            ], $actor), 'RETENTION_RELEASE_STAGE_CAP_EXCEEDED');
        }

        $this->assertSame(0, $this->releaseCount());
    }

    public function test_held_cap_precedes_stage_cap_and_scheduleless_or_stageless_release_keeps_old_behavior(): void
    {
        // Plafon tertahan existing tetap gerbang pertama: nominal yang
        // melampaui held DAN cap tahap ditolak EXCEEDS_HELD. Jadwal kosong
        // menerima stage bebas (perilaku lama); stage null pada kontrak
        // berjadwal hanya tunduk plafon total (perilaku lama).
        [$company, $branch, $project, $contract, $actor] = $this->scenario('10000000.00', [
            ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');
        $this->handover($company, $branch, $project, $actor, ProjectHandover::TYPE_PHO, '2026-05-01');
        $service = app(FinancialTransactionService::class);

        $this->assertDomainCode(fn () => $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '600000.00', 'retention_stage' => 'PHO',
        ], $actor), 'RETENTION_RELEASE_EXCEEDS_HELD');
        $this->assertSame(0, $this->releaseCount());

        $contract->forceFill(['retention_release_schedule' => null])->saveQuietly();
        $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'Bebas',
        ], $actor);
        $this->assertSame(1, $this->releaseCount());

        $contract->forceFill([
            'retention_release_schedule' => [
                ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
            ],
        ])->saveQuietly();
        $txn = $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-11', 'amount' => '100000.00',
        ], $actor);
        $this->assertNull($txn->retention_stage);
        $this->assertSame(2, $this->releaseCount());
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

    private function releaseCount(): int
    {
        return FinancialTransaction::query()
            ->where('category', FinancialTransaction::CATEGORY_RETENTION_RELEASE)
            ->count();
    }

    private function handover(
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        string $type,
        string $date,
    ): ProjectHandover {
        return ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'type' => $type, 'handover_date' => $date, 'recorded_by' => $actor->id,
        ]);
    }

    private function minutes(
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        ProjectHandover $handover,
        string $status,
    ): DocumentAttachment {
        return DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'attachable_type' => ProjectHandover::class, 'attachable_id' => $handover->id,
            'type' => 'signed_minutes', 'status' => $status,
            'submitted_at' => $status === DocumentAttachment::STATUS_SUBMITTED ? now() : null,
            'uploaded_by' => $actor->id,
        ]);
    }

    private function invoice(Company $company, Branch $branch, Project $project, Contract $contract, string $retentionAmount): Invoice
    {
        $opname = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);

        return Invoice::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'opname_period_id' => $opname->id,
            'status' => Invoice::STATUS_APPROVED, 'currency_code' => 'IDR',
            'retention_amount' => $retentionAmount,
        ]);
    }

    /**
     * @param  list<array{stage: string, percent: string, conditions: list<string>}>  $schedule
     * @return array{Company, Branch, Project, Contract, User}
     */
    private function scenario(string $contractValue, ?array $schedule): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => $contractValue, 'currency_code' => 'IDR', 'retention_percent' => '5.00',
            'retention_release_schedule' => $schedule,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        foreach ([4, 5] as $month) {
            ProjectPeriod::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'year' => 2026, 'month' => $month,
                'status' => ProjectPeriod::STATUS_OPEN,
            ]);
        }

        return [$company, $branch, $project, $contract, $actor];
    }
}
