<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Filament\Resources\Pages\ListPayables;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Services\PayableService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PayablePaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_payable_partial_then_full_payment_transitions_and_outstanding_shrinks(): void
    {
        // Payable Open: quantity 40.0000 x unit_price 150000.00 IDR = 6000000.00 (computedAmount).
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario();
        $this->assertSame('6000000.00', $payable->computedAmount());
        $this->assertSame(['IDR' => '6000000.00'], app(PayableService::class)->outstandingByCurrency($project->id));

        app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '2500000.00',
        ], $actor);
        $this->assertSame('PartiallyPaid', $payable->fresh()->status);
        $this->assertSame(['IDR' => '3500000.00'], app(PayableService::class)->outstandingByCurrency($project->id));

        // Transisi Open -> PartiallyPaid: tepat satu audit manual
        // `partially_paid`, tanpa audit generik `updated`/`paid` pada payable.
        $this->assertSame(1, $this->auditCount(Payable::class, (int) $payable->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $payable->id, 'paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $payable->id, 'updated'));

        app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-25', 'amount' => '3500000.00',
        ], $actor);
        $this->assertSame('Paid', $payable->fresh()->status);
        $this->assertSame([], app(PayableService::class)->outstandingByCurrency($project->id));

        // Transisi PartiallyPaid -> Paid: tepat satu audit manual `paid`.
        $this->assertSame(1, $this->auditCount(Payable::class, (int) $payable->id, 'paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $payable->id, 'updated'));
        $this->assertSame(2, $this->payablePaymentCount($payable));
    }

    public function test_payable_allocation_exceeding_remaining_is_rejected_without_writing_cash(): void
    {
        // Review Focus 3: bayar melebihi computedAmount sesudah parsial ->
        // FINANCE_ALLOCATION_EXCEEDS_REMAINING; tidak ada FinancialTransaction baru,
        // status dan outstanding tidak berubah.
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario();

        app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '2500000.00',
        ], $actor);
        $this->assertSame('PartiallyPaid', $payable->fresh()->status);

        // Parsial kedua yang statusnya tetap PartiallyPaid: kas tercatat,
        // tetapi tidak ada audit manual target baru (audit generik
        // `created` transaksi kas adalah satu-satunya baris perubahan itu).
        app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-15', 'amount' => '1000000.00',
        ], $actor);
        $this->assertSame('PartiallyPaid', $payable->fresh()->status);
        $this->assertSame(1, $this->auditCount(Payable::class, (int) $payable->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $payable->id, 'updated'));
        $this->assertSame(2, $this->payablePaymentCount($payable));
        $this->assertSame(['IDR' => '2500000.00'], app(PayableService::class)->outstandingByCurrency($project->id));

        // Sisa 2500000.00; bayar 2500000.01 melampaui -> ditolak sebelum tulis.
        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->payPayable([
                'payable_id' => $payable->id, 'transaction_date' => '2026-04-20', 'amount' => '2500000.01',
            ], $actor),
            'FINANCE_ALLOCATION_EXCEEDS_REMAINING',
        );

        $this->assertSame(2, $this->payablePaymentCount($payable));
        $this->assertSame('PartiallyPaid', $payable->fresh()->status);
        $this->assertSame(['IDR' => '2500000.00'], app(PayableService::class)->outstandingByCurrency($project->id));
        $this->assertSame(1, $this->auditCount(Payable::class, (int) $payable->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $payable->id, 'paid'));
    }

    public function test_paying_paid_payable_is_rejected(): void
    {
        // Pembayaran kedua/ketiga atas payable Paid -> PAYABLE_ALREADY_PAID,
        // tanpa baris kas baru.
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario();

        app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '6000000.00',
        ], $actor);
        $this->assertSame('Paid', $payable->fresh()->status);
        $this->assertSame(1, $this->payablePaymentCount($payable));

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->payPayable([
                'payable_id' => $payable->id, 'transaction_date' => '2026-04-20', 'amount' => '1000000.00',
            ], $actor),
            'PAYABLE_ALREADY_PAID',
        );

        $this->assertSame(1, $this->payablePaymentCount($payable));
        $this->assertSame('Paid', $payable->fresh()->status);
        $this->assertSame([], app(PayableService::class)->outstandingByCurrency($project->id));
    }

    public function test_payable_payment_snapshots_links_and_project_currency(): void
    {
        // Transaksi hasil: category payable_payment, direction out,
        // purchase_order_id/rab_item_id dari snapshot payable,
        // allocation_currency_code = mata uang payable; field transfer
        // dari $data diabaikan (service menurunkan sisanya).
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario();

        $txn = app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $payable->id,
            'transaction_date' => '2026-04-10',
            'amount' => '1000000.00',
            'category' => 'direct_cost',
            'direction' => 'in',
            'allocation_amount' => '999999999.00',
            'allocation_currency_code' => 'USD',
            'rab_item_id' => 999,
            'purchase_order_id' => 888,
            'invoice_id' => 777,
            'payroll_entry_id' => 666,
            'exchange_rate_to_project' => '999.000000',
            'amount_project_currency' => '999999999.00',
            'reference' => 'TRX-PAY-001',
            'notes' => 'Pembayaran hutang supplier parsial',
        ], $actor);

        $this->assertSame('payable_payment', $txn->category);
        $this->assertSame('out', $txn->direction);
        $this->assertSame((int) $payable->id, (int) $txn->payable_id);
        $this->assertSame((int) $po->id, (int) $txn->purchase_order_id);
        $this->assertSame((int) $rabItem->id, (int) $txn->rab_item_id);
        $this->assertSame((int) $project->id, (int) $txn->project_id);
        $this->assertSame('1000000.00', $txn->allocation_amount);
        $this->assertSame('IDR', $txn->allocation_currency_code);
        $this->assertSame('1000000.00', $txn->amount);
        $this->assertSame('IDR', $txn->currency_code);
        $this->assertSame('1.000000', $txn->exchange_rate_to_project);
        $this->assertSame('1000000.00', $txn->amount_project_currency);
        $this->assertSame('2026-04-10', $txn->transaction_date->toDateString());
        $this->assertSame('TRX-PAY-001', $txn->reference);
        $this->assertSame('Pembayaran hutang supplier parsial', $txn->notes);
        $this->assertSame((int) $actor->id, (int) $txn->recorded_by);
        $this->assertNull($txn->invoice_id);
        $this->assertNull($txn->payroll_entry_id);
        $this->assertNull($txn->contract_id);
        $this->assertNull($txn->retention_stage);
        $this->assertNull($txn->counterparty_name);

        // Satu audit generik observer `created` untuk baris kas ini.
        $this->assertSame(1, $this->auditCount(FinancialTransaction::class, (int) $txn->id, 'created'));
    }

    public function test_payable_payment_in_closed_period_is_rechecked_inside_lock(): void
    {
        // Periode ditutup oleh transaksi lain di antara fail-fast dan kunci
        // tidak dapat disimulasikan sekuensial — pin setara: tanggal pada
        // periode Closed -> PERIOD_CLOSED, nol tulisan, status utuh.
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario(periodStatus: ProjectPeriod::STATUS_CLOSED);

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->payPayable([
                'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '1000000.00',
            ], $actor),
            'PERIOD_CLOSED',
        );

        $this->assertSame(0, $this->payablePaymentCount($payable));
        $this->assertSame('Open', $payable->fresh()->status);
        $this->assertSame(['IDR' => '6000000.00'], app(PayableService::class)->outstandingByCurrency($project->id));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $payable->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $payable->id, 'paid'));
    }

    public function test_out_of_scope_actor_cannot_pay_payable(): void
    {
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario();
        $otherCompany = Company::factory()->create(['code' => 'KNS2']);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id, 'code' => 'SBY']);
        $outsider = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id]);

        try {
            app(FinancialTransactionService::class)->payPayable([
                'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '1000000.00',
            ], $outsider);
            $this->fail('Harus melempar AuthorizationException untuk aktor di luar scope.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $this->payablePaymentCount($payable));
        $this->assertSame('Open', $payable->fresh()->status);
    }

    public function test_cross_currency_payment_allocates_in_payable_currency(): void
    {
        // Payable EUR (40.0000 x 100.00 = 4000.00 EUR) pada proyek IDR;
        // pembayaran USD 1000.00 teralokasi 920.00 EUR (rate USD->EUR
        // 0.920000) sedangkan amount_project_currency memakai snapshot
        // USD->IDR 16000.000000 — dua snapshot berbeda, tanpa toleransi
        // pembulatan (P7).
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario(
            projectCurrency: 'IDR',
            payableCurrency: 'EUR',
            unitPrice: '100.00',
        );
        $this->assertSame('4000.00', $payable->computedAmount());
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

        $txn = app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-10',
            'amount' => '1000.00', 'currency_code' => 'USD',
        ], $actor);

        $this->assertSame('USD', $txn->currency_code);
        $this->assertSame('1000.00', $txn->amount);
        $this->assertSame('16000.000000', $txn->exchange_rate_to_project);
        $this->assertSame('16000000.00', $txn->amount_project_currency);
        $this->assertSame('920.00', $txn->allocation_amount);
        $this->assertSame('EUR', $txn->allocation_currency_code);
        $this->assertSame('PartiallyPaid', $payable->fresh()->status);
        $this->assertSame(['EUR' => '3080.00'], app(PayableService::class)->outstandingByCurrency($project->id));
    }

    public function test_payable_payment_validates_amount_and_date_shapes(): void
    {
        // Pola Task 1: nominal regex unsigned > 0 maks 2dp (eksponen ditolak),
        // tanggal parse ketat Y-m-d; keduanya ValidationException per field.
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario();
        $service = app(FinancialTransactionService::class);

        $this->assertValidationField(fn () => $service->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '1e6',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '0.00',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-04-10', 'amount' => '100.001',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->payPayable([
            'payable_id' => $payable->id, 'transaction_date' => '2026-02-30', 'amount' => '1000000.00',
        ], $actor), 'transaction_date');

        $this->assertSame(0, $this->payablePaymentCount($payable));
        $this->assertSame('Open', $payable->fresh()->status);
    }

    public function test_livewire_pay_action_from_list_payables_marks_partially_paid(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period] = $this->scenario();
        $actor->givePermissionTo([
            'procurement.payables.view', 'finance.financial-transactions.create',
        ]);
        $this->actingAs($actor);

        Livewire::test(ListPayables::class)
            ->callTableAction('pay', $payable, data: [
                'transaction_date' => '2026-04-10',
                'amount' => '2500000.00',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('PartiallyPaid', $payable->fresh()->status);
        $this->assertSame(1, $this->payablePaymentCount($payable));
        $this->assertSame(['IDR' => '3500000.00'], app(PayableService::class)->outstandingByCurrency($project->id));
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

    private function payablePaymentCount(Payable $payable): int
    {
        return FinancialTransaction::query()
            ->where('payable_id', $payable->id)
            ->where('category', FinancialTransaction::CATEGORY_PAYABLE_PAYMENT)
            ->count();
    }

    /**
     * Skenario payable Open se-scope aktor: proyek $projectCurrency,
     * payable 40.0000 x $unitPrice dalam $payableCurrency (default IDR
     * 150000.00 = 6000000.00), periode 2026-04 dengan status $periodStatus.
     *
     * @return array{Company, Branch, Project, Supplier, RabItem, PurchaseOrder, PurchaseOrderLine, Payable, User, ProjectPeriod}
     */
    private function scenario(
        string $projectCurrency = 'IDR',
        string $payableCurrency = 'IDR',
        string $unitPrice = '150000.00',
        string $periodStatus = ProjectPeriod::STATUS_OPEN,
    ): array {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => $projectCurrency, 'status' => Project::STATUS_ACTIVE,
        ]);
        $supplier = Supplier::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $rabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'currency_code' => $projectCurrency,
        ]);
        $po = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'supplier_id' => $supplier->id, 'currency_code' => $payableCurrency,
            'status' => PurchaseOrder::STATUS_ISSUED,
        ]);
        $poLine = PurchaseOrderLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'purchase_order_id' => $po->id, 'rab_item_id' => $rabItem->id,
        ]);
        $payable = Payable::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'purchase_order_id' => $po->id, 'purchase_order_line_id' => $poLine->id,
            'supplier_id' => $supplier->id, 'rab_item_id' => $rabItem->id,
            'quantity' => '40.0000', 'unit_price' => $unitPrice,
            'currency_code' => $payableCurrency, 'status' => Payable::STATUS_OPEN,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 4,
            'status' => $periodStatus,
        ]);

        return [$company, $branch, $project, $supplier, $rabItem, $po, $poLine, $payable, $actor, $period];
    }
}
