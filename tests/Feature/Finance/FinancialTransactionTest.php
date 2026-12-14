<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Finance\Filament\Resources\FinancialTransactionResource;
use App\Domains\Finance\Filament\Resources\Pages\CreateFinancialTransaction;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Policies\FinancialTransactionPolicy;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\PurchaseOrder;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class FinancialTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_manual_direct_cost_snapshots_project_currency_amount(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001', 'currency_code' => 'IDR']);
        $rabItem = RabItem::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);

        $txn = app(FinancialTransactionService::class)->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'direct_cost',
            'amount' => '1500000.00',
            'rab_item_id' => $rabItem->id,
        ], $actor);

        $this->assertSame('out', $txn->direction);
        $this->assertSame('IDR', $txn->currency_code);
        $this->assertSame('1.000000', $txn->exchange_rate_to_project);
        $this->assertSame('1500000.00', $txn->amount_project_currency);
        $this->assertNull($txn->allocation_amount);

        $this->assertSame((int) $company->id, (int) $txn->company_id);
        $this->assertSame((int) $branch->id, (int) $txn->branch_id);
        $this->assertSame((int) $project->id, (int) $txn->project_id);
        $this->assertSame((int) $rabItem->id, (int) $txn->rab_item_id);
        $this->assertSame('direct_cost', $txn->category);
        $this->assertSame('1500000.00', $txn->amount);
        $this->assertSame('2026-03-10', $txn->transaction_date->toDateString());
        $this->assertSame((int) $actor->id, (int) $txn->recorded_by);
        $this->assertNull($txn->allocation_currency_code);
        $this->assertNull($txn->purchase_order_id);
        $this->assertNull($txn->payable_id);
        $this->assertNull($txn->invoice_id);
        $this->assertNull($txn->payroll_entry_id);
        $this->assertNull($txn->contract_id);
        $this->assertNull($txn->retention_stage);

        // Satu audit generik observer `created` untuk baris kas ini.
        $this->assertSame(1, $this->auditCount(FinancialTransaction::class, (int) $txn->id, 'created'));
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', FinancialTransaction::class)
            ->where('auditable_id', (int) $txn->id)
            ->count());

        // Fillable persis kolom ledger brief (tanpa SoftDeletes/status).
        $prototype = FinancialTransaction::factory()->make();
        $this->assertSame([
            'company_id',
            'branch_id',
            'project_id',
            'direction',
            'category',
            'transaction_date',
            'amount',
            'currency_code',
            'exchange_rate_to_project',
            'amount_project_currency',
            'allocation_amount',
            'allocation_currency_code',
            'rab_item_id',
            'purchase_order_id',
            'payable_id',
            'invoice_id',
            'payroll_entry_id',
            'contract_id',
            'retention_stage',
            'counterparty_name',
            'reference',
            'notes',
            'recorded_by',
        ], $prototype->getFillable());
        $this->assertFalse(in_array('Illuminate\Database\Eloquent\SoftDeletes', class_uses_recursive(FinancialTransaction::class), true));
    }

    public function test_manual_transaction_in_closed_period_or_without_rate_is_rejected_before_write(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(FinancialTransactionService::class);
        $base = [
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'direct_cost',
            'amount' => '1500000.00',
            'rab_item_id' => $rabItem->id,
        ];

        // Periode Maret Closed (ProjectPeriod status Closed) -> PERIOD_CLOSED, count tetap 0.
        $this->openPeriod($project, 2026, 3, ProjectPeriod::STATUS_CLOSED);
        $this->assertDomainCode(fn () => $service->createManual($base, $actor), 'PERIOD_CLOSED');
        $this->assertSame(0, FinancialTransaction::query()->count());

        // Transaksi USD tanpa baris ExchangeRate menuju IDR -> EXCHANGE_RATE_NOT_FOUND, count tetap 0.
        $this->setPeriodStatus($project, ProjectPeriod::STATUS_OPEN);
        $payload = $base;
        $payload['category'] = 'overhead';
        $payload['rab_item_id'] = null;
        $payload['currency_code'] = 'USD';
        $payload['amount'] = '100.00';
        $this->assertDomainCode(fn () => $service->createManual($payload, $actor), 'EXCHANGE_RATE_NOT_FOUND');
        $this->assertSame(0, FinancialTransaction::query()->count());

        // Proyek Closed -> PROJECT_CLOSED sebelum tulis.
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(fn () => $service->createManual($base, $actor), 'PROJECT_CLOSED');
        $this->assertSame(0, FinancialTransaction::query()->count());
    }

    public function test_combined_closed_period_faults_raise_form_and_rate_errors_before_period_gate(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(FinancialTransactionService::class);

        // Periode Maret Closed DAN amount invalid (eksponen): urutan brief
        // (validasi bentuk + snapshot -> ensureOpen fail-fast) melempar
        // ValidationException field amount, bukan PERIOD_*.
        $this->openPeriod($project, 2026, 3, ProjectPeriod::STATUS_CLOSED);
        $this->assertValidationField(fn () => $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'direct_cost',
            'amount' => '1e6',
            'rab_item_id' => $rabItem->id,
        ], $actor), 'amount');
        $this->assertSame(0, FinancialTransaction::query()->count());

        // Periode Closed DAN rate hilang (USD tanpa baris ExchangeRate):
        // EXCHANGE_RATE_NOT_FOUND mendahului PERIOD_CLOSED.
        $this->assertDomainCode(fn () => $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'overhead',
            'amount' => '100.00',
            'currency_code' => 'USD',
        ], $actor), 'EXCHANGE_RATE_NOT_FOUND');
        $this->assertSame(0, FinancialTransaction::query()->count());
    }

    public function test_overhead_and_other_categories_reject_rab_item(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);
        $service = app(FinancialTransactionService::class);

        // overhead dengan rab_item_id -> ValidationException field rab_item_id
        // (overhead hanya level proyek, tanpa alokasi RabItem).
        $this->assertValidationField(fn () => $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'overhead',
            'amount' => '500000.00',
            'rab_item_id' => $rabItem->id,
        ], $actor), 'rab_item_id');

        // other_expense dengan rab_item_id -> field rab_item_id juga.
        $this->assertValidationField(fn () => $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'other_expense',
            'amount' => '500000.00',
            'rab_item_id' => $rabItem->id,
        ], $actor), 'rab_item_id');

        // other_income dengan rab_item_id -> field rab_item_id juga.
        $this->assertValidationField(fn () => $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'other_income',
            'amount' => '500000.00',
            'rab_item_id' => $rabItem->id,
        ], $actor), 'rab_item_id');

        // other_income pada proyek yang sama tercatat berarah `in`.
        $income = $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-11',
            'category' => 'other_income',
            'amount' => '250000.00',
            'counterparty_name' => 'Penjualan material sisa',
            'reference' => 'INV-EXT-001',
        ], $actor);
        $this->assertSame('in', $income->direction);
        $this->assertSame('other_income', $income->category);
        $this->assertNull($income->rab_item_id);
        $this->assertSame('Penjualan material sisa', $income->counterparty_name);
        $this->assertSame('INV-EXT-001', $income->reference);

        // overhead tanpa rab_item_id sah dan berarah out pada level proyek.
        $overhead = $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-12',
            'category' => 'overhead',
            'amount' => '750000.00',
        ], $actor);
        $this->assertSame('out', $overhead->direction);
        $this->assertNull($overhead->rab_item_id);
        $this->assertSame(2, FinancialTransaction::query()->count());
    }

    public function test_exponent_amount_and_system_category_are_rejected_on_manual_path(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);
        $service = app(FinancialTransactionService::class);
        $base = [
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'direct_cost',
            'amount' => '1500000.00',
            'rab_item_id' => $rabItem->id,
        ];

        // '1e6' -> field amount (eksponen ditolak sebelum bcmath).
        $payload = $base;
        $payload['amount'] = '1e6';
        $this->assertValidationField(fn () => $service->createManual($payload, $actor), 'amount');

        // >2 digit desimal / nol / negatif juga field amount (regex unsigned
        // plan ^\d+(\.\d+)?$, tanpa pembulatan diam-diam).
        foreach (['1.234', '0', '0.00', '-5'] as $invalidAmount) {
            $payload = $base;
            $payload['amount'] = $invalidAmount;
            $this->assertValidationField(fn () => $service->createManual($payload, $actor), 'amount');
        }

        // Tanggal parse ketat Y-m-d -> field transaction_date.
        $payload = $base;
        $payload['transaction_date'] = '2026-02-30';
        $this->assertValidationField(fn () => $service->createManual($payload, $actor), 'transaction_date');
        $payload = $base;
        $payload['transaction_date'] = '10/03/2026';
        $this->assertValidationField(fn () => $service->createManual($payload, $actor), 'transaction_date');

        // Kategori 'termin_receipt' lewat createManual -> field category
        // (kategori sistem vocabulary sah tetap ditolak di jalur manual).
        $payload = $base;
        $payload['category'] = 'termin_receipt';
        $payload['rab_item_id'] = null;
        $this->assertValidationField(fn () => $service->createManual($payload, $actor), 'category');

        $this->assertSame(0, FinancialTransaction::query()->count());
    }

    public function test_cross_currency_manual_transaction_snapshots_rate(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);

        ExchangeRate::factory()->create([
            'company_id' => $company->id,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '16000.000000',
            'effective_at' => '2026-03-01 00:00:00',
        ]);

        $txn = app(FinancialTransactionService::class)->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'other_expense',
            'amount' => '100.00',
            'currency_code' => 'USD',
        ], $actor);

        $this->assertSame('USD', $txn->currency_code);
        $this->assertSame('100.00', $txn->amount);
        $this->assertSame('16000.000000', $txn->exchange_rate_to_project);
        $this->assertSame('1600000.00', $txn->amount_project_currency);
        $this->assertSame('out', $txn->direction);
    }

    public function test_out_of_scope_actor_cannot_create_manual_transaction(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);
        $service = app(FinancialTransactionService::class);
        $base = [
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'direct_cost',
            'amount' => '1500000.00',
            'rab_item_id' => $rabItem->id,
        ];

        // Aktor branch lain (se-company) -> AuthorizationException.
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $branchOutsider = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $otherBranch->id,
        ]);
        try {
            $service->createManual($base, $branchOutsider);
            $this->fail('Harus melempar AuthorizationException untuk aktor branch lain.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Aktor company lain -> AuthorizationException.
        $companyOutsider = User::factory()->create([
            'company_id' => Company::factory()->create()->id, 'branch_id' => null,
        ]);
        try {
            $service->createManual($base, $companyOutsider);
            $this->fail('Harus melempar AuthorizationException untuk aktor company lain.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, FinancialTransaction::query()->count());
    }

    public function test_manual_direct_cost_rejects_unusable_rab_item_and_purchase_order(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);
        $service = app(FinancialTransactionService::class);
        $base = [
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'direct_cost',
            'amount' => '1500000.00',
        ];

        // RabItem terarsip -> FINANCE_RAB_ITEM_NOT_USABLE (anti-arsip).
        $archivedItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $archivedItem->delete();
        $payload = $base;
        $payload['rab_item_id'] = $archivedItem->id;
        $this->assertDomainCode(fn () => $service->createManual($payload, $actor), 'FINANCE_RAB_ITEM_NOT_USABLE');

        // RabItem proyek lain -> FINANCE_RAB_ITEM_NOT_USABLE.
        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
        ]);
        $foreignItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $otherProject->id,
        ]);
        $payload = $base;
        $payload['rab_item_id'] = $foreignItem->id;
        $this->assertDomainCode(fn () => $service->createManual($payload, $actor), 'FINANCE_RAB_ITEM_NOT_USABLE');

        // PO proyek lain -> FINANCE_PURCHASE_ORDER_NOT_USABLE.
        $foreignPo = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $otherProject->id,
        ]);
        $payload = $base;
        $payload['rab_item_id'] = $rabItem->id;
        $payload['purchase_order_id'] = $foreignPo->id;
        $this->assertDomainCode(fn () => $service->createManual($payload, $actor), 'FINANCE_PURCHASE_ORDER_NOT_USABLE');

        // PO terarsip proyek sama -> FINANCE_PURCHASE_ORDER_NOT_USABLE.
        $archivedPo = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $archivedPo->delete();
        $payload['purchase_order_id'] = $archivedPo->id;
        $this->assertDomainCode(fn () => $service->createManual($payload, $actor), 'FINANCE_PURCHASE_ORDER_NOT_USABLE');

        $this->assertSame(0, FinancialTransaction::query()->count());

        // PO proyek sama tanpa trashed sah pada direct_cost dan tersimpan.
        $po = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $txn = $service->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'direct_cost',
            'amount' => '1500000.00',
            'rab_item_id' => $rabItem->id,
            'purchase_order_id' => $po->id,
        ], $actor);
        $this->assertSame((int) $po->id, (int) $txn->purchase_order_id);
        $this->assertSame(1, FinancialTransaction::query()->count());
    }

    public function test_manual_path_ignores_system_fields(): void
    {
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);

        $txn = app(FinancialTransactionService::class)->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'overhead',
            'amount' => '500000.00',
            // Field sistem di $data manual diabaikan: tidak pernah ditulis.
            'payable_id' => 999,
            'invoice_id' => 999,
            'payroll_entry_id' => 999,
            'contract_id' => 999,
            'allocation_amount' => '500000.00',
            'allocation_currency_code' => 'IDR',
            'retention_stage' => 'PHO',
        ], $actor);

        $this->assertNull($txn->payable_id);
        $this->assertNull($txn->invoice_id);
        $this->assertNull($txn->payroll_entry_id);
        $this->assertNull($txn->contract_id);
        $this->assertNull($txn->allocation_amount);
        $this->assertNull($txn->allocation_currency_code);
        $this->assertNull($txn->retention_stage);
    }

    public function test_financial_transaction_policy_gates_manual_create_and_no_update_surface(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);
        $actor->givePermissionTo([
            'finance.financial-transactions.view', 'finance.financial-transactions.create',
        ]);
        $record = app(FinancialTransactionService::class)->createManual([
            'project_id' => $project->id,
            'transaction_date' => '2026-03-10',
            'category' => 'overhead',
            'amount' => '500000.00',
        ], $actor);

        $policy = app(FinancialTransactionPolicy::class);
        $this->assertTrue($policy->viewAny($actor));
        $this->assertTrue($policy->view($actor, $record));
        $this->assertTrue($policy->create($actor));
        // Ledger append-only: update selalu false dan tidak ada method delete.
        $this->assertFalse($policy->update($actor, $record));
        $this->assertFalse(method_exists($policy, 'delete'));
        $this->assertFalse(FinancialTransactionResource::canEdit($record));
        $this->assertFalse(FinancialTransactionResource::canDelete($record));
        $this->assertFalse(FinancialTransactionResource::canDeleteAny());

        // Tanpa permission view -> viewAny/view false.
        $actor->revokePermissionTo('finance.financial-transactions.view');
        $this->assertFalse($policy->viewAny($actor));
        $this->assertFalse($policy->view($actor, $record));
    }

    public function test_livewire_create_financial_transaction_persists_manual_row_with_rate_snapshot(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($project, 2026, 3);
        $actor->givePermissionTo([
            'finance.financial-transactions.view', 'finance.financial-transactions.create',
        ]);
        $this->actingAs($actor);

        ExchangeRate::factory()->create([
            'company_id' => $company->id,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '16000.000000',
            'effective_at' => '2026-03-01 00:00:00',
        ]);

        Livewire::test(CreateFinancialTransaction::class)
            ->fillForm([
                'project_id' => $project->id,
                'transaction_date' => '2026-03-10',
                'category' => 'direct_cost',
                'amount' => '100.00',
                'currency_code' => 'USD',
                'rab_item_id' => $rabItem->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = FinancialTransaction::query()->sole();
        $this->assertSame('direct_cost', $record->category);
        $this->assertSame('out', $record->direction);
        $this->assertSame('USD', $record->currency_code);
        $this->assertSame('16000.000000', $record->exchange_rate_to_project);
        $this->assertSame('1600000.00', $record->amount_project_currency);
        $this->assertSame((int) $rabItem->id, (int) $record->rab_item_id);
        $this->assertSame((int) $actor->id, (int) $record->recorded_by);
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

    /**
     * @return array{Company, Branch, Project, RabItem, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001', 'currency_code' => 'IDR',
        ]);
        $rabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);

        return [$company, $branch, $project, $rabItem, $actor];
    }

    private function openPeriod(Project $project, int $year, int $month, string $status = ProjectPeriod::STATUS_OPEN): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'year' => $year, 'month' => $month,
            'status' => $status,
        ]);
    }

    private function setPeriodStatus(Project $project, string $status): void
    {
        ProjectPeriod::query()
            ->where('project_id', $project->id)
            ->where('year', 2026)
            ->where('month', 3)
            ->firstOrFail()
            ->forceFill(['status' => $status])
            ->saveQuietly();
    }
}
