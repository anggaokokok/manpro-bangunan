<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\FieldHR\Filament\Resources\Pages\ListPayrollEntries;
use App\Domains\FieldHR\Filament\Resources\Pages\ViewPayrollEntry;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\FieldHR\Services\PayrollEntryService;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\Payable;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PayrollPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_payroll_partial_then_full_payment_transitions_status(): void
    {
        // PayrollEntry worker amount 1500000.00 IDR (Tahap 6, terbit via PayrollEntryService::create).
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();
        $this->assertSame('1500000.00', $payroll->amount);
        $this->assertSame('Open', $payroll->fresh()->status);

        app(FinancialTransactionService::class)->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '500000.00',
        ], $actor);
        $this->assertSame('PartiallyPaid', $payroll->fresh()->status);

        // Transisi Open -> PartiallyPaid: tepat satu audit manual
        // `partially_paid`, tanpa audit generik `updated`/`paid` pada payroll.
        $this->assertSame(1, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'updated'));

        app(FinancialTransactionService::class)->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-20', 'amount' => '1000000.00',
        ], $actor);
        $this->assertSame('Paid', $payroll->fresh()->status);

        // Transisi PartiallyPaid -> Paid: tepat satu audit manual `paid`.
        $this->assertSame(1, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'updated'));
        $this->assertSame(2, $this->payrollPaymentCount($payroll));

        // Pembayaran upah BUKAN Payable: tidak ada baris hutang lahir.
        $this->assertSame(0, Payable::query()->count());
    }

    public function test_payroll_allocation_exceeding_amount_is_rejected_without_writing_cash(): void
    {
        // Sekali bayar 1500000.01 atas amount 1500000.00 -> FINANCE_ALLOCATION_EXCEEDS_REMAINING;
        // nol transaksi payroll_payment; status tetap Open.
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->payPayroll([
                'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '1500000.01',
            ], $actor),
            'FINANCE_ALLOCATION_EXCEEDS_REMAINING',
        );

        $this->assertSame(0, $this->payrollPaymentCount($payroll));
        $this->assertSame('Open', $payroll->fresh()->status);
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'updated'));
    }

    public function test_paying_paid_payroll_is_rejected(): void
    {
        // Pembayaran atas payroll Paid -> PAYROLL_ALREADY_PAID, tanpa baris kas baru.
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();

        app(FinancialTransactionService::class)->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '1500000.00',
        ], $actor);
        $this->assertSame('Paid', $payroll->fresh()->status);
        $this->assertSame(1, $this->payrollPaymentCount($payroll));
        $this->assertSame(1, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'paid'));

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->payPayroll([
                'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-20', 'amount' => '100000.00',
            ], $actor),
            'PAYROLL_ALREADY_PAID',
        );

        $this->assertSame(1, $this->payrollPaymentCount($payroll));
        $this->assertSame('Paid', $payroll->fresh()->status);
    }

    public function test_new_payroll_entry_defaults_to_open_status(): void
    {
        // Baris dari PayrollEntryService::create sesudah migrasi berstatus
        // Open tanpa diisi service (default model/DB), amount historis utuh.
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();

        $this->assertSame('Open', PayrollEntry::STATUS_OPEN);
        $this->assertSame('PartiallyPaid', PayrollEntry::STATUS_PARTIALLY_PAID);
        $this->assertSame('Paid', PayrollEntry::STATUS_PAID);
        $this->assertSame('Open', $payroll->fresh()->status);
        $this->assertSame('1500000.00', $payroll->fresh()->amount);
        $this->assertContains('status', $payroll->getFillable());
    }

    public function test_payroll_payment_links_rab_item_snapshot(): void
    {
        // Transaksi hasil memuat rab_item_id payroll dan allocation_amount
        // dalam mata uang payroll; field transfer dari $data diabaikan
        // (service menurunkan sisanya) dan payable_id tetap null.
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();

        $txn = app(FinancialTransactionService::class)->payPayroll([
            'payroll_entry_id' => $payroll->id,
            'transaction_date' => '2026-04-10',
            'amount' => '500000.00',
            'category' => 'direct_cost',
            'direction' => 'in',
            'allocation_amount' => '999999999.00',
            'allocation_currency_code' => 'USD',
            'rab_item_id' => 999,
            'payable_id' => 888,
            'invoice_id' => 777,
            'exchange_rate_to_project' => '999.000000',
            'amount_project_currency' => '999999999.00',
            'reference' => 'TRX-UPAH-001',
            'notes' => 'Pembayaran upah parsial',
        ], $actor);

        $this->assertSame('payroll_payment', $txn->category);
        $this->assertSame('out', $txn->direction);
        $this->assertSame((int) $payroll->id, (int) $txn->payroll_entry_id);
        $this->assertSame((int) $rabItem->id, (int) $txn->rab_item_id);
        $this->assertSame((int) $project->id, (int) $txn->project_id);
        $this->assertSame('500000.00', $txn->allocation_amount);
        $this->assertSame('IDR', $txn->allocation_currency_code);
        $this->assertSame('500000.00', $txn->amount);
        $this->assertSame('IDR', $txn->currency_code);
        $this->assertSame('1.000000', $txn->exchange_rate_to_project);
        $this->assertSame('500000.00', $txn->amount_project_currency);
        $this->assertSame('2026-04-10', $txn->transaction_date->toDateString());
        $this->assertSame('TRX-UPAH-001', $txn->reference);
        $this->assertSame('Pembayaran upah parsial', $txn->notes);
        $this->assertSame((int) $actor->id, (int) $txn->recorded_by);
        $this->assertNull($txn->payable_id);
        $this->assertNull($txn->invoice_id);
        $this->assertNull($txn->contract_id);
        $this->assertNull($txn->retention_stage);
        $this->assertNull($txn->purchase_order_id);
        $this->assertNull($txn->counterparty_name);
        $this->assertSame(0, Payable::query()->count());

        // Satu audit generik observer `created` untuk baris kas ini.
        $this->assertSame(1, $this->auditCount(FinancialTransaction::class, (int) $txn->id, 'created'));
    }

    public function test_payroll_payment_in_closed_period_and_closed_project_is_rejected(): void
    {
        // Tanggal pembayaran pada periode Closed -> PERIOD_CLOSED; proyek
        // Closed -> PROJECT_CLOSED; keduanya nol tulisan, status utuh.
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario(
            paymentPeriodStatus: ProjectPeriod::STATUS_CLOSED,
        );

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->payPayroll([
                'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '500000.00',
            ], $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame(0, $this->payrollPaymentCount($payroll));
        $this->assertSame('Open', $payroll->fresh()->status);

        // Periode dibuka lagi, proyek ditutup: tetap ditolak sebelum tulis.
        ProjectPeriod::query()
            ->where('project_id', $project->id)
            ->where('year', 2026)
            ->where('month', 4)
            ->firstOrFail()
            ->forceFill(['status' => ProjectPeriod::STATUS_OPEN])
            ->saveQuietly();
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->payPayroll([
                'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '500000.00',
            ], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame(0, $this->payrollPaymentCount($payroll));
        $this->assertSame('Open', $payroll->fresh()->status);
    }

    public function test_second_partial_payment_without_status_change_writes_no_target_audit(): void
    {
        // Parsial kedua yang statusnya tetap PartiallyPaid: kas tercatat,
        // tetapi tidak ada audit manual target baru dan tanpa `updated`.
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();

        app(FinancialTransactionService::class)->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '500000.00',
        ], $actor);
        app(FinancialTransactionService::class)->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-15', 'amount' => '250000.00',
        ], $actor);

        $this->assertSame('PartiallyPaid', $payroll->fresh()->status);
        $this->assertSame(1, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'updated'));
        $this->assertSame(2, $this->payrollPaymentCount($payroll));
    }

    public function test_cross_currency_payment_allocates_in_payroll_currency(): void
    {
        // Payroll EUR 4000.00 (snapshot mata uang payroll) pada proyek IDR;
        // pembayaran USD 1000.00 teralokasi 920.00 EUR (rate USD->EUR
        // 0.920000) sedangkan amount_project_currency memakai snapshot
        // USD->IDR 16000.000000 — dua snapshot berbeda, tanpa toleransi
        // pembulatan (P7, pola lintas mata uang Task 5).
        [$company, $branch, $project, $worker, $rabItem, $actor] = $this->baseScenario();
        $payroll = PayrollEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'number' => 'PAYROLL-XEUR-001', 'worker_id' => $worker->id,
            'subcontractor_id' => null, 'rab_item_id' => $rabItem->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '4000.00', 'currency_code' => 'EUR', 'recorded_by' => $actor->id,
        ]);
        $this->assertSame('Open', $payroll->fresh()->status);
        ExchangeRate::factory()->create([
            'company_id' => $company->id,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '16000.000000',
            'effective_at' => '2026-04-01 00:00:00',
        ]);
        ExchangeRate::factory()->create([
            'company_id' => $company->id,
            'from_currency' => 'USD',
            'to_currency' => 'EUR',
            'rate' => '0.920000',
            'effective_at' => '2026-04-01 00:00:00',
        ]);

        $txn = app(FinancialTransactionService::class)->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10',
            'amount' => '1000.00', 'currency_code' => 'USD',
        ], $actor);

        $this->assertSame('USD', $txn->currency_code);
        $this->assertSame('1000.00', $txn->amount);
        $this->assertSame('16000.000000', $txn->exchange_rate_to_project);
        $this->assertSame('16000000.00', $txn->amount_project_currency);
        $this->assertSame('920.00', $txn->allocation_amount);
        $this->assertSame('EUR', $txn->allocation_currency_code);
        $this->assertSame('PartiallyPaid', $payroll->fresh()->status);
    }

    public function test_payroll_payment_validates_amount_and_date_shapes(): void
    {
        // Pola Task 1/5: nominal regex unsigned > 0 maks 2dp (eksponen ditolak),
        // tanggal parse ketat Y-m-d; keduanya ValidationException per field.
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();
        $service = app(FinancialTransactionService::class);

        $this->assertValidationField(fn () => $service->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '1e6',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '0.00',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '100.001',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-02-30', 'amount' => '500000.00',
        ], $actor), 'transaction_date');

        $this->assertSame(0, $this->payrollPaymentCount($payroll));
        $this->assertSame('Open', $payroll->fresh()->status);
    }

    public function test_out_of_scope_actor_cannot_pay_payroll(): void
    {
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();
        $otherCompany = Company::factory()->create(['code' => 'KNS2']);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id, 'code' => 'SBY']);
        $outsider = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id]);

        try {
            app(FinancialTransactionService::class)->payPayroll([
                'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-04-10', 'amount' => '500000.00',
            ], $outsider);
            $this->fail('Harus melempar AuthorizationException untuk aktor di luar scope.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $this->payrollPaymentCount($payroll));
        $this->assertSame('Open', $payroll->fresh()->status);
    }

    public function test_livewire_pay_action_from_list_payroll_entries_marks_partially_paid(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $worker, $rabItem, $actor, $payroll] = $this->scenario();
        $actor->givePermissionTo([
            'fieldhr.payroll-entries.view', 'finance.financial-transactions.create',
        ]);
        $this->actingAs($actor);

        // Kolom status tampil pada view record (baris lama berstatus Open).
        Livewire::test(ViewPayrollEntry::class, ['record' => (int) $payroll->id])
            ->assertSee('Open');

        Livewire::test(ListPayrollEntries::class)
            ->callTableAction('pay', $payroll, data: [
                'transaction_date' => '2026-04-10',
                'amount' => '500000.00',
            ])
            ->assertHasNoTableActionErrors()
            ->assertTableColumnStateSet('status', 'PartiallyPaid', $payroll);

        $this->assertSame('PartiallyPaid', $payroll->fresh()->status);
        $this->assertSame(1, $this->payrollPaymentCount($payroll));

        Livewire::test(ViewPayrollEntry::class, ['record' => (int) $payroll->id])
            ->assertSee('PartiallyPaid');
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

    private function payrollPaymentCount(PayrollEntry $payroll): int
    {
        return FinancialTransaction::query()
            ->where('payroll_entry_id', $payroll->id)
            ->where('category', FinancialTransaction::CATEGORY_PAYROLL_PAYMENT)
            ->count();
    }

    /**
     * Skenario payroll Open se-scope aktor: proyek Active IDR, worker aktif,
     * RabItem proyek, periode upah Mar 2026 Open (service payroll) dan
     * periode pembayaran Apr 2026 berstatus $paymentPeriodStatus. Payroll
     * terbit via PayrollEntryService::create senilai $payrollAmount.
     *
     * @return array{Company, Branch, Project, Worker, RabItem, User, PayrollEntry}
     */
    private function scenario(
        string $payrollAmount = '1500000.00',
        string $paymentPeriodStatus = ProjectPeriod::STATUS_OPEN,
        bool $withRabItem = true,
    ): array {
        [$company, $branch, $project, $worker, $rabItem, $actor] = $this->baseScenario($paymentPeriodStatus);

        $payroll = app(PayrollEntryService::class)->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => $payrollAmount, 'worker_id' => $worker->id,
            'rab_item_id' => $withRabItem ? $rabItem->id : null,
        ], $actor);

        return [$company, $branch, $project, $worker, $rabItem, $actor, $payroll];
    }

    /**
     * Fondasi skenario tanpa payroll: company/branch/proyek Active IDR,
     * worker aktif, RabItem proyek, aktor se-scope dengan konteks company,
     * periode Mar 2026 Open dan Apr 2026 berstatus $paymentPeriodStatus.
     *
     * @return array{Company, Branch, Project, Worker, RabItem, User}
     */
    private function baseScenario(string $paymentPeriodStatus = ProjectPeriod::STATUS_OPEN): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $worker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $rabItem = $this->rabItem($company, $branch, $project);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 4,
            'status' => $paymentPeriodStatus,
        ]);

        return [$company, $branch, $project, $worker, $rabItem, $actor];
    }

    private function rabItem(Company $company, Branch $branch, Project $project): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000', 'currency_code' => 'IDR',
        ]);
    }
}
