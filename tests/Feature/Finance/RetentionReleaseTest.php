<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Filament\Resources\Pages\ListContracts;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RetentionReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_release_retention_records_cash_out_against_held_total(): void
    {
        // Dua invoice Approved|Paid: retention_amount 400000.00 + 100000.00 = tertahan 500000.00.
        // Kontrak dengan jadwal [{stage: 'PHO', percent: '2.00'}, {stage: 'FHO', percent: '3.00'}].
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '400000.00');
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_PAID, '100000.00');

        $txn = app(FinancialTransactionService::class)->releaseRetention([
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10',
            'amount' => '200000.00',
            'retention_stage' => 'PHO',
        ], $actor);

        $this->assertSame('out', $txn->direction);
        $this->assertSame('retention_release', $txn->category);
        $this->assertSame('PHO', $txn->retention_stage);
        $this->assertSame('200000.00', $txn->amount_project_currency);
        $this->assertNull($txn->invoice_id);
        $this->assertNull($txn->rab_item_id);

        // Kas level kontrak/proyek: tautan kontrak terisi, tautan item/alokasi dipaksa null.
        $this->assertSame((int) $project->id, (int) $txn->project_id);
        $this->assertSame((int) $contract->id, (int) $txn->contract_id);
        $this->assertSame('200000.00', $txn->amount);
        $this->assertSame('IDR', $txn->currency_code);
        $this->assertSame('1.000000', $txn->exchange_rate_to_project);
        $this->assertNull($txn->allocation_amount);
        $this->assertNull($txn->allocation_currency_code);
        $this->assertNull($txn->purchase_order_id);
        $this->assertNull($txn->payable_id);
        $this->assertNull($txn->payroll_entry_id);
        $this->assertSame((int) $actor->id, (int) $txn->recorded_by);
        $this->assertSame(1, $this->releaseCount());
        $this->assertSame(1, $this->auditCount(FinancialTransaction::class, (int) $txn->id, 'created'));
    }

    public function test_release_exceeding_held_retention_is_rejected(): void
    {
        // Sesudah lepas 200000.00 di atas, lepas 300000.01 -> RETENTION_RELEASE_EXCEEDS_HELD
        // (sisa tertahan tepat 300000.00); lepas tepat 300000.00 berhasil; lepas 0.01 berikutnya ditolak.
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '400000.00');
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_PAID, '100000.00');
        $service = app(FinancialTransactionService::class);

        $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '200000.00', 'retention_stage' => 'PHO',
        ], $actor);

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-11', 'amount' => '300000.01', 'retention_stage' => 'FHO',
            ], $actor),
            'RETENTION_RELEASE_EXCEEDS_HELD',
        );
        $this->assertSame(1, $this->releaseCount());

        $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-12', 'amount' => '300000.00', 'retention_stage' => 'FHO',
        ], $actor);
        $this->assertSame(2, $this->releaseCount());

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-13', 'amount' => '0.01', 'retention_stage' => 'FHO',
            ], $actor),
            'RETENTION_RELEASE_EXCEEDS_HELD',
        );
        $this->assertSame(2, $this->releaseCount());
    }

    public function test_release_stage_must_exist_in_contract_schedule_when_schedule_present(): void
    {
        // Stage 'Bebas' pada kontrak berjadwal -> RETENTION_RELEASE_STAGE_UNKNOWN, nol tulisan;
        // kontrak tanpa jadwal menerima stage bebas sebagai data.
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');
        $service = app(FinancialTransactionService::class);

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'Bebas',
            ], $actor),
            'RETENTION_RELEASE_STAGE_UNKNOWN',
        );
        $this->assertSame(0, $this->releaseCount());

        $contract->forceFill(['retention_release_schedule' => null])->saveQuietly();

        $txn = $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'Bebas',
        ], $actor);

        $this->assertSame('Bebas', $txn->retention_stage);
        $this->assertSame(1, $this->releaseCount());
    }

    public function test_release_with_wrong_contract_is_rejected(): void
    {
        // Kontrak proyek lain -> RETENTION_CONTRACT_MISMATCH, nol tulisan.
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');
        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $otherContract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $otherProject->id,
            'currency_code' => 'IDR',
        ]);

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $otherContract->id,
                'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'PHO',
            ], $actor),
            'RETENTION_CONTRACT_MISMATCH',
        );

        $this->assertSame(0, $this->releaseCount());
    }

    public function test_release_ignores_draft_and_rejected_invoice_retention(): void
    {
        // Invoice Draft ber-retensi 400000.00 dan Rejected 100000.00 tidak menambah plafon:
        // pelepasan sebesar retensi Draft ditolak RETENTION_RELEASE_EXCEEDS_HELD (tertahan 0.00).
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_DRAFT, '400000.00');
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_REJECTED, '100000.00');
        $service = app(FinancialTransactionService::class);

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-10', 'amount' => '400000.00', 'retention_stage' => 'PHO',
            ], $actor),
            'RETENTION_RELEASE_EXCEEDS_HELD',
        );
        $this->assertSame(0, $this->releaseCount());

        // Invoice Approved menerbitkan plafon: nominal yang sama kini lolos.
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');

        $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '400000.00', 'retention_stage' => 'PHO',
        ], $actor);
        $this->assertSame(1, $this->releaseCount());
    }

    public function test_release_in_closed_period_and_closed_project_is_rejected(): void
    {
        // Tanggal pelepasan pada periode Closed -> PERIOD_CLOSED; proyek Closed ->
        // PROJECT_CLOSED (brief mengunci Closed menolak pelepasan); keduanya nol tulisan.
        [$company, $branch, $project, $contract, $actor] = $this->scenario(
            periodStatus: ProjectPeriod::STATUS_CLOSED,
        );
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');
        $service = app(FinancialTransactionService::class);

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'PHO',
            ], $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame(0, $this->releaseCount());

        ProjectPeriod::query()
            ->where('project_id', $project->id)
            ->where('year', 2026)
            ->where('month', 5)
            ->firstOrFail()
            ->forceFill(['status' => ProjectPeriod::STATUS_OPEN])
            ->saveQuietly();
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-10', 'amount' => '100000.00', 'retention_stage' => 'PHO',
            ], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame(0, $this->releaseCount());
    }

    public function test_cross_currency_release_caps_on_project_amount(): void
    {
        // Plafon dibandingkan pada amount_project_currency terkonversi, bukan nominal:
        // tertahan IDR 500000.00; lepas USD 100.00 @16000 = IDR 1600000.00 ditolak,
        // lepas USD 20.00 (= IDR 320000.00) lolos, USD 20.00 berikutnya ditolak.
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');
        ExchangeRate::factory()->create([
            'company_id' => $company->id,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '16000.000000',
            'effective_at' => '2026-05-01 00:00:00',
        ]);
        $service = app(FinancialTransactionService::class);

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-10', 'amount' => '100.00',
                'currency_code' => 'USD', 'retention_stage' => 'PHO',
            ], $actor),
            'RETENTION_RELEASE_EXCEEDS_HELD',
        );
        $this->assertSame(0, $this->releaseCount());

        $txn = $service->releaseRetention([
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '20.00',
            'currency_code' => 'USD', 'retention_stage' => 'PHO',
            'reference' => 'TRX-RET-USD-001',
        ], $actor);

        $this->assertSame('USD', $txn->currency_code);
        $this->assertSame('20.00', $txn->amount);
        $this->assertSame('16000.000000', $txn->exchange_rate_to_project);
        $this->assertSame('320000.00', $txn->amount_project_currency);
        $this->assertSame('TRX-RET-USD-001', $txn->reference);
        $this->assertNull($txn->allocation_amount);

        $this->assertDomainCode(
            fn () => $service->releaseRetention([
                'project_id' => $project->id, 'contract_id' => $contract->id,
                'transaction_date' => '2026-05-11', 'amount' => '20.00',
                'currency_code' => 'USD', 'retention_stage' => 'FHO',
            ], $actor),
            'RETENTION_RELEASE_EXCEEDS_HELD',
        );
        $this->assertSame(1, $this->releaseCount());
    }

    public function test_release_ignores_system_fields_in_payload_and_trims_stage(): void
    {
        // Field transfer pada $data diabaikan: service menurunkan category/direction/
        // contract_id dan memaksa null pada rab/po/payable/invoice/payroll/alokasi;
        // retention_stage di-trim sebelum validasi jadwal dan penyimpanan.
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');

        $txn = app(FinancialTransactionService::class)->releaseRetention([
            'project_id' => $project->id,
            'contract_id' => $contract->id,
            'transaction_date' => '2026-05-10',
            'amount' => '150000.00',
            'retention_stage' => '  PHO  ',
            'category' => 'direct_cost',
            'direction' => 'in',
            'rab_item_id' => 999,
            'purchase_order_id' => 888,
            'payable_id' => 777,
            'invoice_id' => 666,
            'payroll_entry_id' => 555,
            'allocation_amount' => '999999999.00',
            'allocation_currency_code' => 'USD',
            'exchange_rate_to_project' => '999.000000',
            'amount_project_currency' => '999999999.00',
            'counterparty_name' => 'Pihak Lain',
            'reference' => 'TRX-RET-001',
            'notes' => 'Pelepasan tahap PHO',
        ], $actor);

        $this->assertSame('retention_release', $txn->category);
        $this->assertSame('out', $txn->direction);
        $this->assertSame('PHO', $txn->retention_stage);
        $this->assertSame('150000.00', $txn->amount_project_currency);
        $this->assertSame('1.000000', $txn->exchange_rate_to_project);
        $this->assertSame('TRX-RET-001', $txn->reference);
        $this->assertSame('Pelepasan tahap PHO', $txn->notes);
        $this->assertNull($txn->rab_item_id);
        $this->assertNull($txn->purchase_order_id);
        $this->assertNull($txn->payable_id);
        $this->assertNull($txn->invoice_id);
        $this->assertNull($txn->payroll_entry_id);
        $this->assertNull($txn->allocation_amount);
        $this->assertNull($txn->allocation_currency_code);
        $this->assertNull($txn->counterparty_name);
    }

    public function test_release_validates_amount_and_date_shapes(): void
    {
        // Pola Task 1: nominal regex unsigned > 0 maks 2dp (eksponen ditolak),
        // tanggal parse ketat Y-m-d; keduanya ValidationException per field, nol tulisan.
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');
        $service = app(FinancialTransactionService::class);
        $base = [
            'project_id' => $project->id, 'contract_id' => $contract->id, 'retention_stage' => 'PHO',
        ];

        $this->assertValidationField(fn () => $service->releaseRetention([
            ...$base, 'transaction_date' => '2026-05-10', 'amount' => '1e6',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->releaseRetention([
            ...$base, 'transaction_date' => '2026-05-10', 'amount' => '0.00',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->releaseRetention([
            ...$base, 'transaction_date' => '2026-05-10', 'amount' => '100.001',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->releaseRetention([
            ...$base, 'transaction_date' => '2026-02-30', 'amount' => '100000.00',
        ], $actor), 'transaction_date');

        $this->assertSame(0, $this->releaseCount());
    }

    public function test_livewire_release_retention_action_from_list_contracts_persists_cash_out(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $contract, $actor] = $this->scenario();
        $this->invoice($company, $branch, $project, $contract, Invoice::STATUS_APPROVED, '500000.00');
        $actor->givePermissionTo([
            'contract.contracts.view', 'finance.financial-transactions.create',
        ]);
        $this->actingAs($actor);

        Livewire::test(ListContracts::class)
            ->callTableAction('releaseRetention', $contract, data: [
                'transaction_date' => '2026-05-10',
                'amount' => '125000.00',
                'retention_stage' => 'PHO',
                'reference' => 'TRX-RET-LW-001',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(1, $this->releaseCount());
        $txn = FinancialTransaction::query()
            ->where('category', FinancialTransaction::CATEGORY_RETENTION_RELEASE)
            ->firstOrFail();
        $this->assertSame('out', $txn->direction);
        $this->assertSame('PHO', $txn->retention_stage);
        $this->assertSame('125000.00', $txn->amount_project_currency);
        $this->assertSame((int) $contract->id, (int) $txn->contract_id);
        $this->assertSame('TRX-RET-LW-001', $txn->reference);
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

    private function assertValidationField(callable $callback, string $field): void
    {
        try {
            $callback();
            $this->fail("Harus melempar ValidationException field {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function auditCount(string $modelClass, int $recordId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', $modelClass)
            ->where('auditable_id', $recordId)
            ->where('event', $event)
            ->count();
    }

    private function releaseCount(): int
    {
        return FinancialTransaction::query()
            ->where('category', FinancialTransaction::CATEGORY_RETENTION_RELEASE)
            ->count();
    }

    /**
     * Invoice fixture pengikat/penahan retensi pada proyek+kontrak skenario.
     */
    private function invoice(
        Company $company,
        Branch $branch,
        Project $project,
        Contract $contract,
        string $status,
        string $retentionAmount,
    ): Invoice {
        $opname = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);

        return Invoice::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'opname_period_id' => $opname->id,
            'status' => $status, 'currency_code' => 'IDR',
            'retention_amount' => $retentionAmount,
        ]);
    }

    /**
     * Skenario proyek Active IDR berperiode Mei 2026 berstatus
     * $periodStatus, kontrak berjadwal PHO/FHO, aktor se-scope strict.
     *
     * @return array{Company, Branch, Project, Contract, User}
     */
    private function scenario(string $periodStatus = ProjectPeriod::STATUS_OPEN): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'currency_code' => 'IDR', 'retention_percent' => '5.00',
            'retention_release_schedule' => [
                ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
                ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []],
            ],
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        // Penyesuaian fixture Tahap 8 (brief Task 7 (a)): seluruh
        // fixture sukses melepas tahap PHO/FHO — seed catatan serah
        // terima factory 2026-05-01 (sebelum tanggal transaksi
        // fixture 2026-05-10+). Tanpa perubahan nominal/plafon.
        foreach ([ProjectHandover::TYPE_PHO, ProjectHandover::TYPE_FHO] as $type) {
            ProjectHandover::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'type' => $type, 'handover_date' => '2026-05-01', 'notes' => null, 'recorded_by' => $actor->id,
            ]);
        }
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 5,
            'status' => $periodStatus,
        ]);

        return [$company, $branch, $project, $contract, $actor];
    }
}
