<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvoicePaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_partial_receipt_keeps_approved_and_full_receipt_with_berkas_marks_paid(): void
    {
        // Invoice Approved net_amount 7600000.00, BA signed_minutes + invoice_document terpasang Submitted.
        Storage::fake('s3');
        [$company, $branch, $project, $invoice, $actor] = $this->approvedInvoice();
        $this->attachBerkas($invoice, 'signed_minutes', $actor);
        $this->attachBerkas($invoice, 'invoice_document', $actor);

        $first = app(FinancialTransactionService::class)->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '3000000.00',
        ], $actor);
        $this->assertSame('in', $first->direction);
        $this->assertSame('termin_receipt', $first->category);
        $this->assertSame('3000000.00', $first->allocation_amount);
        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->assertSame('3000000.00', app(InvoiceService::class)->receivedAmount($invoice->id));
        $this->assertSame(['IDR' => '4600000.00'], app(InvoiceService::class)->outstandingByCurrency($project->id));

        // Parsial belum bertransisi: tidak ada audit manual `paid` pada invoice.
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));

        app(FinancialTransactionService::class)->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-20', 'amount' => '4600000.00',
        ], $actor);
        $this->assertSame('Paid', $invoice->fresh()->status);

        // Tepat satu audit manual `paid` saat transisi benar-benar terjadi;
        // tanpa audit generik `updated` pada invoice.
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));
        $this->assertSame([], app(InvoiceService::class)->outstandingByCurrency($project->id));
    }

    public function test_full_receipt_without_signed_ba_stays_approved_until_berkas_complete(): void
    {
        // Review Focus 2: terima penuh 7600000.00 tanpa BA -> tetap Approved (transaksi tercatat).
        // Attach invoice_document -> tetap Approved. Attach signed_minutes (terakhir) -> Paid.
        Storage::fake('s3');
        [$company, $branch, $project, $invoice, $actor] = $this->approvedInvoice();

        $receipt = app(FinancialTransactionService::class)->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '7600000.00',
        ], $actor);

        $this->assertSame('7600000.00', $receipt->allocation_amount);
        $this->assertSame(1, $this->terminReceiptCount($invoice));
        $this->assertSame('7600000.00', app(InvoiceService::class)->receivedAmount($invoice->id));
        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));

        $this->attachBerkas($invoice, 'invoice_document', $actor);
        $this->assertSame('Approved', $invoice->fresh()->status);

        $this->attachBerkas($invoice, 'signed_minutes', $actor);
        $this->assertSame('Paid', $invoice->fresh()->status);
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));
    }

    public function test_receive_exceeding_net_is_rejected_without_writing_cash(): void
    {
        // Amount melebihi sisa sesudah parsial -> FINANCE_ALLOCATION_EXCEEDS_REMAINING,
        // hitungan transaksi termin_receipt tidak berubah.
        [$company, $branch, $project, $invoice, $actor] = $this->approvedInvoice();

        app(FinancialTransactionService::class)->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '3000000.00',
        ], $actor);
        $this->assertSame(1, $this->terminReceiptCount($invoice));

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-20', 'amount' => '4600000.01',
            ], $actor),
            'FINANCE_ALLOCATION_EXCEEDS_REMAINING',
        );

        $this->assertSame(1, $this->terminReceiptCount($invoice));
        $this->assertSame('3000000.00', app(InvoiceService::class)->receivedAmount($invoice->id));
        $this->assertSame('Approved', $invoice->fresh()->status);
    }

    public function test_receive_on_unapproved_or_paid_invoice_is_rejected(): void
    {
        // Draft -> INVOICE_NOT_PAYABLE; sesudah Paid, penerimaan berikutnya -> kode yang sama.
        Storage::fake('s3');
        [$company, $branch, $project, $invoice, $actor] = $this->approvedInvoice(withBerkas: true);
        [$draft, $draftActor] = $this->draftInvoice();

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $draft->id, 'transaction_date' => '2026-04-10', 'amount' => '1000000.00',
            ], $draftActor),
            'INVOICE_NOT_PAYABLE',
        );
        $this->assertSame(0, $this->terminReceiptCount($draft));

        app(FinancialTransactionService::class)->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '7600000.00',
        ], $actor);
        $this->assertSame('Paid', $invoice->fresh()->status);
        $this->assertSame(1, $this->terminReceiptCount($invoice));

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-20', 'amount' => '1000000.00',
            ], $actor),
            'INVOICE_NOT_PAYABLE',
        );
        $this->assertSame(1, $this->terminReceiptCount($invoice));
        $this->assertSame('7600000.00', app(InvoiceService::class)->receivedAmount($invoice->id));
    }

    public function test_receive_in_closed_period_or_closed_project_is_rejected(): void
    {
        // Periode tanggal transaksi Closed -> PERIOD_CLOSED sebelum tulis;
        // proyek Closed -> PROJECT_CLOSED.
        [$company, $branch, $project, $invoice, $actor, $checker, $period] = $this->approvedInvoice();

        $period->forceFill(['status' => ProjectPeriod::STATUS_CLOSED])->saveQuietly();

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '1000000.00',
            ], $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame(0, $this->terminReceiptCount($invoice));

        $period->forceFill(['status' => ProjectPeriod::STATUS_OPEN])->saveQuietly();
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '1000000.00',
            ], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame(0, $this->terminReceiptCount($invoice));
        $this->assertSame('Approved', $invoice->fresh()->status);
    }

    public function test_cross_currency_receipt_allocates_in_invoice_currency(): void
    {
        // Penerimaan USD dengan rate ter-seed: allocation_amount IDR terkonversi
        // dan amount_project_currency mengikuti snapshot proyek.
        [$company, $branch, $project, $invoice, $actor] = $this->approvedInvoice();
        ExchangeRate::factory()->create([
            'company_id' => $company->id,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '16000.000000',
            'effective_at' => '2026-04-01 00:00:00',
        ]);

        $receipt = app(FinancialTransactionService::class)->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10',
            'amount' => '100.00', 'currency_code' => 'USD',
        ], $actor);

        $this->assertSame('USD', $receipt->currency_code);
        $this->assertSame('100.00', $receipt->amount);
        $this->assertSame('termin_receipt', $receipt->category);
        $this->assertSame('16000.000000', $receipt->exchange_rate_to_project);
        $this->assertSame('1600000.00', $receipt->amount_project_currency);
        $this->assertSame('1600000.00', $receipt->allocation_amount);
        $this->assertSame('IDR', $receipt->allocation_currency_code);
        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->assertSame('1600000.00', app(InvoiceService::class)->receivedAmount($invoice->id));

        // Plafon memakai nominal terkonversi mata uang invoice: USD 375.01
        // setara IDR 6.000.160,00 melampaui sisa 6.000.000,00.
        $this->assertDomainCode(
            fn () => app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-20',
                'amount' => '375.01', 'currency_code' => 'USD',
            ], $actor),
            'FINANCE_ALLOCATION_EXCEEDS_REMAINING',
        );
        $this->assertSame(1, $this->terminReceiptCount($invoice));
    }

    public function test_receive_ignores_transfer_fields_from_data(): void
    {
        // Field transfer (category/direction/allocation_*/rab_item_id/payable_id/
        // payroll_entry_id/contract_id) dari $data diabaikan; service menurunkan
        // category termin_receipt, direction in, invoice_id, project_id invoice.
        [$company, $branch, $project, $invoice, $actor] = $this->approvedInvoice();
        $itemId = (int) Invoice::query()->withoutGlobalScopes()->findOrFail($invoice->id)->lines()->value('rab_item_id');

        $receipt = app(FinancialTransactionService::class)->receiveInvoicePayment([
            'invoice_id' => $invoice->id,
            'transaction_date' => '2026-04-10',
            'amount' => '1000000.00',
            'category' => 'direct_cost',
            'direction' => 'out',
            'allocation_amount' => '999999999.00',
            'allocation_currency_code' => 'USD',
            'rab_item_id' => $itemId,
            'payable_id' => 123,
            'payroll_entry_id' => 456,
            'contract_id' => 789,
            'exchange_rate_to_project' => '999.000000',
            'amount_project_currency' => '999999999.00',
            'reference' => 'TRX-001',
            'notes' => 'Transfer owner termin 1',
        ], $actor);

        $this->assertSame('termin_receipt', $receipt->category);
        $this->assertSame('in', $receipt->direction);
        $this->assertSame('1000000.00', $receipt->allocation_amount);
        $this->assertSame('IDR', $receipt->allocation_currency_code);
        $this->assertSame((int) $invoice->id, (int) $receipt->invoice_id);
        $this->assertSame((int) $project->id, (int) $receipt->project_id);
        $this->assertSame('1.000000', $receipt->exchange_rate_to_project);
        $this->assertSame('1000000.00', $receipt->amount_project_currency);
        $this->assertSame('TRX-001', $receipt->reference);
        $this->assertSame('Transfer owner termin 1', $receipt->notes);
        $this->assertNull($receipt->rab_item_id);
        $this->assertNull($receipt->payable_id);
        $this->assertNull($receipt->payroll_entry_id);
        $this->assertNull($receipt->contract_id);
        $this->assertSame((int) $actor->id, (int) $receipt->recorded_by);
    }

    public function test_receive_validates_amount_and_date_shapes(): void
    {
        // Pola Task 1: nominal regex unsigned > 0 maks 2dp (eksponen ditolak),
        // tanggal parse ketat Y-m-d; keduanya ValidationException per field.
        [$company, $branch, $project, $invoice, $actor] = $this->approvedInvoice();
        $service = app(FinancialTransactionService::class);

        $this->assertValidationField(fn () => $service->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '1e6',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '0.00',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '100.001',
        ], $actor), 'amount');

        $this->assertValidationField(fn () => $service->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-02-30', 'amount' => '1000000.00',
        ], $actor), 'transaction_date');

        $this->assertSame(0, $this->terminReceiptCount($invoice));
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

    private function terminReceiptCount(Invoice $invoice): int
    {
        return FinancialTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('category', FinancialTransaction::CATEGORY_TERMIN_RECEIPT)
            ->count();
    }

    private function attachBerkas(Invoice $invoice, string $type, User $actor): void
    {
        app(InvoiceService::class)->attachBerkas(
            (int) $invoice->id,
            $type,
            UploadedFile::fake()->create($type.'.pdf', 120, 'application/pdf'),
            $actor,
            'Owner Representative',
        );
    }

    /**
     * Skenario termin Approved net 7600000.00 (gross 8000000.00,
     * retensi 5.00%). Bila $withBerkas, kedua berkas gate Submitted
     * sudah terpasang sesudah approval.
     *
     * @return array{Company, Branch, Project, Invoice, User, User, ProjectPeriod}
     */
    private function approvedInvoice(bool $withBerkas = false): array
    {
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $period = $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $service->createDraft([
            'opname_period_id' => $opname->id,
            'invoice_date' => '2026-04-05',
        ], $maker);
        $request = $service->submitForApproval((int) $invoice->id, $maker);
        app(ApprovalService::class)->approve($request->id, (int) $checker->id);
        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->assertSame('7600000.00', bcadd((string) $invoice->fresh()->net_amount, '0', 2));

        if ($withBerkas) {
            $this->attachBerkas($invoice, 'signed_minutes', $maker);
            $this->attachBerkas($invoice, 'invoice_document', $maker);
        }

        return [$company, $branch, $project, $invoice->fresh(), $maker, $checker, $period];
    }

    /**
     * @return array{Invoice, User}
     */
    private function draftInvoice(): array
    {
        // Draft pada proyek kedua terisolasi (kode unik tersendiri):
        // opname pemicu yang sama tidak dapat membuat Draft kedua
        // karena penjaga anti-dobel termin mengikat.
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname] = $this->scenarioWithApprovedOpname('10.0000', '100000000.00', '2');
        $this->useCompanyContext($maker);

        $draft = app(InvoiceService::class)->createDraft([
            'opname_period_id' => $opname->id,
            'invoice_date' => '2026-04-05',
        ], $maker);
        $this->assertSame('Draft', $draft->status);

        return [$draft, $maker];
    }

    private function seedInvoiceChain(Company $company): void
    {
        app(ApprovalConfigService::class)->seedDefault('invoice', (int) $company->id, [
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);
    }

    private function periodRow(Company $company, Branch $branch, Project $project, int $month, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => $month,
            'status' => $status,
        ]);
    }

    /**
     * @return array{Company, Branch, Project, Contract, RabItem, User, User}
     */
    private function scenario(string $contractValue = '100000000.00', string $suffix = ''): array
    {
        $company = Company::factory()->create(['code' => 'KNS'.$suffix]);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT'.$suffix]);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001'.$suffix,
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => $contractValue, 'currency_code' => 'IDR', 'retention_percent' => '5.00',
        ]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_APPROVED,
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'volume' => '100.0000', 'unit_price' => '200000.00',
            'currency_code' => 'IDR',
        ]);
        $maker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $maker->assignRole('Direksi');
        $checker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker->assignRole('Direksi');

        return [$company, $branch, $project, $contract, $item, $maker, $checker];
    }

    /**
     * @return array{Company, Branch, Project, Contract, RabItem, User, User, OpnamePeriod}
     */
    private function scenarioWithApprovedOpname(string $volume, string $contractValue = '100000000.00', string $suffix = ''): array
    {
        [$company, $branch, $project, $contract, $item, $maker, $checker] = $this->scenario($contractValue, $suffix);
        $opname = $this->makeApprovedOpname($company, $branch, $project, $item, $maker, '2026-03-01', '2026-03-31', $volume);

        return [$company, $branch, $project, $contract, $item, $maker, $checker, $opname];
    }

    private function makeApprovedOpname(Company $company, Branch $branch, Project $project, RabItem $item, User $actor, string $start, string $end, string $volume): OpnamePeriod
    {
        $opname = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'period_start' => $start, 'period_end' => $end, 'status' => OpnamePeriod::STATUS_APPROVED,
        ]);
        $dailyReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'report_date' => $start, 'reported_by' => $actor->id,
        ]);
        ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'daily_report_id' => $dailyReport->id, 'rab_item_id' => $item->id, 'opname_period_id' => $opname->id,
            'measured_by' => $actor->id, 'progress_date' => $start, 'period_volume' => $volume,
            'cumulative_volume' => null, 'status' => ProgressEntry::STATUS_APPROVED,
        ]);

        return $opname;
    }
}
