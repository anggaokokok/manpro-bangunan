<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\FieldHR\Services\PayrollEntryService;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Models\InvoiceLine;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Services\PayableService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TahapTujuhEndToEndTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_tahap7_criteria_termin_paid_traces_to_approved_opname_and_allocations_reconcile(): void
    {
        // Proyek contoh IDR, kontrak 100000000.00 retensi 5.00% jadwal
        // FHO 5.00%, item A 100.0000 x 200000.00 revisi Approved,
        // periode Mar/Apr/Mei 2026 Open. Opname Approved via factory
        // Field (Approved + cumulative terisi; gate opname dibuktikan
        // Tahap 5/6) — rantai Finance sesudahnya lewat service nyata.
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $revision, $item, $maker, $checker] = $this->scenario();
        $invoiceService = app(InvoiceService::class);
        $cashService = app(FinancialTransactionService::class);

        // 1) Termin atas opname Submitted -> INVOICE_OPNAME_NOT_APPROVED,
        // tanpa invoice/baris baru. Entry Submitted tidak masuk
        // hitungan Approved kumulatif sesudahnya.
        $submittedOpname = $this->makeOpnameEntry(
            $company, $branch, $project, $item, $maker,
            '2026-02-01', '2026-02-28', '5.0000', null,
            OpnamePeriod::STATUS_SUBMITTED, ProgressEntry::STATUS_SUBMITTED,
        );
        $this->assertDomainCode(fn () => $invoiceService->createDraft([
            'opname_period_id' => $submittedOpname->id,
            'invoice_date' => '2026-04-05',
        ], $maker), 'INVOICE_OPNAME_NOT_APPROVED');
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());

        // 2) Opname1 Approved period 40.0000: gross 8000000.00,
        // retensi 400000.00, net 7600000.00; faktur pajak sebagai data.
        $opname1 = $this->makeApprovedOpname(
            $company, $branch, $project, $item, $maker, '2026-03-01', '2026-03-31', '40.0000', '40.0000',
        );
        $invoice1 = $invoiceService->createDraft([
            'opname_period_id' => $opname1->id,
            'invoice_date' => '2026-04-05',
            'tax_invoice_number' => '010.000-26.00000001',
            'tax_invoice_date' => '2026-04-05',
        ], $maker);
        $this->assertSame('Draft', $invoice1->status);
        $this->assertNull($invoice1->number);
        $this->assertSame('8000000.00', $invoice1->gross_amount);
        $this->assertSame('400000.00', $invoice1->retention_amount);
        $this->assertSame('7600000.00', $invoice1->net_amount);
        $this->assertSame('010.000-26.00000001', $invoice1->tax_invoice_number);
        $this->assertSame('2026-04-05', $invoice1->tax_invoice_date->toDateString());
        $line1 = $invoice1->lines->first();
        $this->assertNotNull($line1);
        $this->assertSame('40.0000', $line1->cumulative_volume);
        $this->assertSame('8000000.00', $line1->cumulative_amount);
        $this->assertSame('0.00', $line1->prior_gross_amount);
        $this->assertSame('8000000.00', $line1->gross_amount);

        // Submit bernomor urut pertama; self-approve ditolak tanpa
        // membakar/mengubah nomor, checker approve -> Approved.
        $request1 = $invoiceService->submitForApproval((int) $invoice1->id, $maker);
        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $invoice1->fresh()->number);
        $this->assertSame('Submitted', $invoice1->fresh()->status);
        $this->assertSame(1, $this->registryCount());
        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request1->id, (int) $maker->id),
            'SELF_APPROVAL_FORBIDDEN',
        );
        $this->assertSame('Submitted', $invoice1->fresh()->status);
        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $invoice1->fresh()->number);
        $this->assertSame(1, $this->registryCount());
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice1->id, 'approved'));

        app(ApprovalService::class)->approve($request1->id, (int) $checker->id);
        $this->assertSame('Approved', $invoice1->fresh()->status);
        $this->assertSame((int) $checker->id, (int) $invoice1->fresh()->approved_by);
        $this->assertNotNull($invoice1->fresh()->approved_at);

        // Berkas gate sesudah approval: BA signed_minutes +
        // invoice_document Submitted dan usable untuk gate Paid.
        $this->attachBerkas($invoice1, 'signed_minutes', $maker);
        $this->attachBerkas($invoice1, 'invoice_document', $maker);
        $attachmentService = app(DocumentAttachmentService::class);
        $this->assertTrue($attachmentService->usableForGate(Invoice::class, (int) $invoice1->id, 'signed_minutes'));
        $this->assertTrue($attachmentService->usableForGate(Invoice::class, (int) $invoice1->id, 'invoice_document'));
        $this->assertSame(2, $invoice1->fresh()->gateDocuments()->count());

        // 3) Parsial 3000000.00 tetap Approved; lunas 4600000.00 -> Paid.
        $firstReceipt = $cashService->receiveInvoicePayment([
            'invoice_id' => $invoice1->id, 'transaction_date' => '2026-04-10', 'amount' => '3000000.00',
        ], $maker);
        $this->assertSame('termin_receipt', $firstReceipt->category);
        $this->assertSame('in', $firstReceipt->direction);
        $this->assertSame((int) $invoice1->id, (int) $firstReceipt->invoice_id);
        $this->assertSame('3000000.00', $firstReceipt->allocation_amount);
        $this->assertSame('IDR', $firstReceipt->allocation_currency_code);
        $this->assertSame('Approved', $invoice1->fresh()->status);
        $this->assertSame('3000000.00', $invoiceService->receivedAmount((int) $invoice1->id));
        $this->assertSame(['IDR' => '4600000.00'], $invoiceService->outstandingByCurrency((int) $project->id));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice1->id, 'paid'));

        $cashService->receiveInvoicePayment([
            'invoice_id' => $invoice1->id, 'transaction_date' => '2026-04-20', 'amount' => '4600000.00',
        ], $maker);
        $this->assertSame('Paid', $invoice1->fresh()->status);
        $this->assertSame('7600000.00', $invoiceService->receivedAmount((int) $invoice1->id));
        $this->assertSame([], $invoiceService->outstandingByCurrency((int) $project->id));
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice1->id, 'paid'));

        // 4) Opname2 Approved period 10 kumulatif 50: invoice kedua
        // gross delta 2000000.00, retensi 100000.00, net 1900000.00,
        // nomor berikutnya dalam bucket sama, terima penuh -> Paid.
        $opname2 = $this->makeApprovedOpname(
            $company, $branch, $project, $item, $maker, '2026-04-01', '2026-04-30', '10.0000', '50.0000',
        );
        $invoice2 = $invoiceService->createDraft([
            'opname_period_id' => $opname2->id,
            'invoice_date' => '2026-05-05',
            'tax_invoice_number' => '010.000-26.00000002',
            'tax_invoice_date' => '2026-05-05',
        ], $maker);
        $this->assertSame('2000000.00', $invoice2->gross_amount);
        $this->assertSame('100000.00', $invoice2->retention_amount);
        $this->assertSame('1900000.00', $invoice2->net_amount);
        $line2 = $invoice2->lines->first();
        $this->assertNotNull($line2);
        $this->assertSame('50.0000', $line2->cumulative_volume);
        $this->assertSame('10000000.00', $line2->cumulative_amount);
        $this->assertSame('8000000.00', $line2->prior_gross_amount);
        $this->assertSame('2000000.00', $line2->gross_amount);

        $request2 = $invoiceService->submitForApproval((int) $invoice2->id, $maker);
        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000002', $invoice2->fresh()->number);
        $this->assertSame(2, $this->registryCount());
        app(ApprovalService::class)->approve($request2->id, (int) $checker->id);
        $this->assertSame('Approved', $invoice2->fresh()->status);

        $this->attachBerkas($invoice2, 'signed_minutes', $maker);
        $this->attachBerkas($invoice2, 'invoice_document', $maker);
        $cashService->receiveInvoicePayment([
            'invoice_id' => $invoice2->id, 'transaction_date' => '2026-05-10', 'amount' => '1900000.00',
        ], $maker);
        $this->assertSame('Paid', $invoice2->fresh()->status);
        $this->assertSame([], $invoiceService->outstandingByCurrency((int) $project->id));

        // Invoice ketiga atas opname2 tidak mendobel kumulatif.
        $this->assertDomainCode(fn () => $invoiceService->createDraft([
            'opname_period_id' => $opname2->id,
            'invoice_date' => '2026-05-06',
        ], $maker), 'INVOICE_GROSS_EXCEEDS_ELIGIBLE');
        $this->assertSame(2, Invoice::query()->count());

        // 5) Telusur: opname pemicu Approved; setiap baris kas termin
        // terhubung invoice + allocation_amount dan berjumlah net.
        foreach ([[$invoice1, $opname1, '7600000.00'], [$invoice2, $opname2, '1900000.00']] as [$invoice, $opname, $net]) {
            $fresh = $invoice->fresh();
            $this->assertNotNull($fresh);
            $this->assertSame((int) $opname->id, (int) $fresh->opname_period_id);
            $this->assertSame('Approved', $fresh->opnamePeriod->status);
            $this->assertSame($net, (string) $fresh->net_amount);
            $receipts = $this->terminReceipts($fresh);
            $this->assertSame($net, $this->allocationSum($receipts));
            $this->assertSame($net, $invoiceService->receivedAmount((int) $fresh->id));
            foreach ($receipts as $receipt) {
                $this->assertSame((int) $fresh->id, (int) $receipt->invoice_id);
                $this->assertNotNull($receipt->allocation_amount);
                $this->assertSame('IDR', $receipt->allocation_currency_code);
            }
        }
        $this->assertSame(
            ['3000000.00', '4600000.00'],
            $this->terminReceipts($invoice1->fresh())->map(fn (FinancialTransaction $row): string => (string) $row->allocation_amount)->all(),
        );
        $this->assertSame(
            ['1900000.00'],
            $this->terminReceipts($invoice2->fresh())->map(fn (FinancialTransaction $row): string => (string) $row->allocation_amount)->all(),
        );
    }

    public function test_tahap7_payables_payroll_retention_and_budget_actual_reconcile(): void
    {
        // Retensi tertahan dari dua invoice Paid rantai nyata
        // (400000.00 + 100000.00) di proyek contoh yang sama.
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $revision, $item, $maker, $checker] = $this->scenario();
        $cashService = app(FinancialTransactionService::class);
        $budgetService = app(BudgetActualService::class);

        $opname1 = $this->makeApprovedOpname(
            $company, $branch, $project, $item, $maker, '2026-03-01', '2026-03-31', '40.0000', '40.0000',
        );
        $invoice1 = $this->driveInvoiceToPaid($opname1, '2026-04-05', $maker, $checker, [
            ['2026-04-10', '3000000.00'],
            ['2026-04-20', '4600000.00'],
        ]);
        $opname2 = $this->makeApprovedOpname(
            $company, $branch, $project, $item, $maker, '2026-04-01', '2026-04-30', '10.0000', '50.0000',
        );
        $invoice2 = $this->driveInvoiceToPaid($opname2, '2026-05-05', $maker, $checker, [
            ['2026-05-10', '1900000.00'],
        ]);
        $this->assertSame('Paid', $invoice1->fresh()->status);
        $this->assertSame('Paid', $invoice2->fresh()->status);
        $this->assertSame('400000.00', (string) $invoice1->fresh()->retention_amount);
        $this->assertSame('100000.00', (string) $invoice2->fresh()->retention_amount);
        $this->assertSame(
            '500000.00',
            bcadd((string) $invoice1->fresh()->retention_amount, (string) $invoice2->fresh()->retention_amount, 2),
        );

        // Komponen actual item A: material out, payable subkon Open,
        // payroll Open, kas manual direct_cost.
        $this->stockMovementOut($company, $branch, $project, $item, $maker);
        $subPayable = $this->subcontractorPayable($company, $branch, $project, $item, $maker);
        $this->assertSame('1500000.00', $subPayable->computedAmount());
        $this->assertSame('Open', $subPayable->fresh()->status);
        $this->assertSame(['IDR' => '1500000.00'], app(PayableService::class)->outstandingByCurrency((int) $project->id));
        $payroll = $this->payrollEntry($company, $branch, $project, $item, $maker);
        $this->assertSame('800000.00', (string) $payroll->fresh()->amount);
        $this->assertSame('Open', $payroll->fresh()->status);
        $direct = $cashService->createManual([
            'project_id' => (int) $project->id,
            'transaction_date' => '2026-03-15',
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'amount' => '200000.00',
            'rab_item_id' => (int) $item->id,
        ], $maker);
        $this->assertSame('direct_cost', $direct->category);
        $this->assertSame((int) $item->id, (int) $direct->rab_item_id);

        // Potret sebelum pembayaran penyelesaian: actual sudah 4jt.
        $rowBefore = $budgetService->forRabItem($item, $maker);
        $this->assertSame('1500000.00', $rowBefore['material_actual_amount']);
        $this->assertSame('1500000.00', $rowBefore['subcontractor_actual_amount']);
        $this->assertSame('800000.00', $rowBefore['payroll_actual_amount']);
        $this->assertSame('200000.00', $rowBefore['direct_cash_amount']);
        $this->assertSame('4000000.00', $rowBefore['actual_amount']);
        $this->assertSame('16000000.00', $rowBefore['variance_amount']);

        // 1) Bayar penuh payable subkon dari penerimaan termin ->
        // Paid; outstanding hutang proyek kosong sesudahnya.
        $payableTxn = $cashService->payPayable([
            'payable_id' => $subPayable->id, 'transaction_date' => '2026-05-12', 'amount' => '1500000.00',
        ], $maker);
        $this->assertSame('Paid', $subPayable->fresh()->status);
        $this->assertSame('payable_payment', $payableTxn->category);
        $this->assertSame('out', $payableTxn->direction);
        $this->assertSame((int) $subPayable->id, (int) $payableTxn->payable_id);
        $this->assertSame((int) $item->id, (int) $payableTxn->rab_item_id);
        $this->assertSame('1500000.00', $payableTxn->allocation_amount);
        $this->assertSame('1500000.00', $payableTxn->amount_project_currency);
        $this->assertSame([], app(PayableService::class)->outstandingByCurrency((int) $project->id));

        // Bayar penuh upah item A -> Paid lewat kas yang sama.
        $payrollTxn = $cashService->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-05-13', 'amount' => '800000.00',
        ], $maker);
        $this->assertSame('Paid', $payroll->fresh()->status);
        $this->assertSame('payroll_payment', $payrollTxn->category);
        $this->assertSame('out', $payrollTxn->direction);
        $this->assertSame((int) $payroll->id, (int) $payrollTxn->payroll_entry_id);
        $this->assertSame((int) $item->id, (int) $payrollTxn->rab_item_id);
        $this->assertSame('800000.00', $payrollTxn->allocation_amount);
        $this->assertSame('800000.00', $payrollTxn->amount_project_currency);

        // Kas penyelesaian tidak menggandakan actual.
        $this->assertSame($rowBefore, $budgetService->forRabItem($item, $maker));

        // 2) Lepas retensi 500000.00 tahap FHO; 0.01 berikutnya
        // melampaui tertahan. Penyesuaian fixture Tahap 8 (brief
        // Task 7 (b)): seed catatan FHO factory proyek yang sama
        // sebelum pelepasan tahap FHO (tanggal sebelum pelepasan);
        // tanpa perubahan nominal/plafon alur.
        ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'type' => ProjectHandover::TYPE_FHO, 'handover_date' => '2026-05-01',
            'notes' => null, 'recorded_by' => $maker->id,
        ]);
        $release = $cashService->releaseRetention([
            'project_id' => (int) $project->id,
            'contract_id' => (int) $contract->id,
            'transaction_date' => '2026-05-20',
            'amount' => '500000.00',
            'retention_stage' => 'FHO',
        ], $maker);
        $this->assertSame('retention_release', $release->category);
        $this->assertSame('out', $release->direction);
        $this->assertSame('FHO', $release->retention_stage);
        $this->assertSame((int) $contract->id, (int) $release->contract_id);
        $this->assertSame('500000.00', $release->amount_project_currency);
        $this->assertNull($release->rab_item_id);
        $this->assertNull($release->invoice_id);
        $this->assertNull($release->allocation_amount);
        $this->assertSame(1, $this->categoryCount(FinancialTransaction::CATEGORY_RETENTION_RELEASE));

        $this->assertDomainCode(fn () => $cashService->releaseRetention([
            'project_id' => (int) $project->id,
            'contract_id' => (int) $contract->id,
            'transaction_date' => '2026-05-21',
            'amount' => '0.01',
            'retention_stage' => 'FHO',
        ], $maker), 'RETENTION_RELEASE_EXCEEDS_HELD');
        $this->assertSame(1, $this->categoryCount(FinancialTransaction::CATEGORY_RETENTION_RELEASE));

        // 3) Overhead manual 500000.00 level proyek.
        $overhead = $cashService->createManual([
            'project_id' => (int) $project->id,
            'transaction_date' => '2026-05-22',
            'category' => FinancialTransaction::CATEGORY_OVERHEAD,
            'amount' => '500000.00',
        ], $maker);
        $this->assertSame('overhead', $overhead->category);
        $this->assertSame('out', $overhead->direction);
        $this->assertSame('500000.00', $overhead->amount_project_currency);
        $this->assertNull($overhead->rab_item_id);

        // 4) Budget-actual cocok komponennya; overhead terpisah
        // dari baris dan total item.
        $result = $budgetService->forProject((int) $project->id, $maker);
        $this->assertSame((int) $project->id, $result['project_id']);
        $this->assertSame('IDR', $result['currency_code']);
        $this->assertSame((int) $revision->id, $result['rab_revision_id']);
        $this->assertSame('500000.00', $result['overhead_amount']);
        $this->assertSame('500000.00', $budgetService->overheadForProject((int) $project->id, $maker));
        $this->assertCount(1, $result['items']);
        $row = $result['items'][0];
        $this->assertSame((int) $item->id, $row['rab_item_id']);
        $this->assertSame('20000000.00', $row['budget_amount']);
        $this->assertSame('1500000.00', $row['material_actual_amount']);
        $this->assertSame('1500000.00', $row['subcontractor_actual_amount']);
        $this->assertSame('800000.00', $row['payroll_actual_amount']);
        $this->assertSame('200000.00', $row['direct_cash_amount']);
        $this->assertSame('4000000.00', $row['actual_amount']);
        $this->assertSame('16000000.00', $row['variance_amount']);
        $this->assertSame('20000000.00', $result['totals']['budget_amount']);
        $this->assertSame('4000000.00', $result['totals']['actual_amount']);
        $this->assertSame('16000000.00', $result['totals']['variance_amount']);
        $this->assertSame($rowBefore, $row);
    }

    public function test_tahap7_closed_period_and_closed_project_block_new_money_but_history_reads(): void
    {
        // Sampel lintas task: submit pada invoice_date periode Closed
        // dan kas manual pada proyek Closed menolak uang baru,
        // histori lama tetap terbaca utuh.
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $revision, $item, $maker, $checker] = $this->scenario();
        $invoiceService = app(InvoiceService::class);
        $cashService = app(FinancialTransactionService::class);
        $budgetService = app(BudgetActualService::class);

        // Histori lama: invoice1 Approved bernomor + komponen actual.
        $opname1 = $this->makeApprovedOpname(
            $company, $branch, $project, $item, $maker, '2026-03-01', '2026-03-31', '40.0000', '40.0000',
        );
        $invoice1 = $invoiceService->createDraft([
            'opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05',
        ], $maker);
        $request1 = $invoiceService->submitForApproval((int) $invoice1->id, $maker);
        app(ApprovalService::class)->approve($request1->id, (int) $checker->id);
        $this->assertSame('Approved', $invoice1->fresh()->status);
        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $invoice1->fresh()->number);

        $opname2 = $this->makeApprovedOpname(
            $company, $branch, $project, $item, $maker, '2026-04-01', '2026-04-30', '10.0000', '50.0000',
        );
        $invoice2 = $invoiceService->createDraft([
            'opname_period_id' => $opname2->id, 'invoice_date' => '2026-05-05',
        ], $maker);
        $this->stockMovementOut($company, $branch, $project, $item, $maker);
        $cashService->createManual([
            'project_id' => (int) $project->id,
            'transaction_date' => '2026-03-15',
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'amount' => '200000.00',
            'rab_item_id' => (int) $item->id,
        ], $maker);

        $budgetBefore = $budgetService->forProject((int) $project->id, $maker);
        $this->assertSame('1700000.00', $budgetBefore['totals']['actual_amount']);
        $this->assertSame('1500000.00', $budgetBefore['items'][0]['material_actual_amount']);
        $this->assertSame('200000.00', $budgetBefore['items'][0]['direct_cash_amount']);
        $outstandingBefore = $invoiceService->outstandingByCurrency((int) $project->id);
        $this->assertSame(['IDR' => '7600000.00'], $outstandingBefore);
        $cashCountBefore = FinancialTransaction::query()->count();

        // Submit invoice2 pada Mei (periode Closed) -> PERIOD_CLOSED
        // tanpa nomor terbakar: Draft, number null, registry tetap 1.
        $mayPeriod = $this->periodFor($project, 2026, 5);
        $mayPeriod->forceFill(['status' => ProjectPeriod::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(
            fn () => $invoiceService->submitForApproval((int) $invoice2->id, $maker),
            'PERIOD_CLOSED',
        );
        $this->assertSame('Draft', $invoice2->fresh()->status);
        $this->assertNull($invoice2->fresh()->number);
        $this->assertSame(1, $this->registryCount());
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice2->id, 'submitted'));

        // Kas manual pada proyek Closed -> PROJECT_CLOSED, nol tulisan.
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(fn () => $cashService->createManual([
            'project_id' => (int) $project->id,
            'transaction_date' => '2026-04-10',
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'amount' => '100000.00',
            'rab_item_id' => (int) $item->id,
        ], $maker), 'PROJECT_CLOSED');
        $this->assertSame($cashCountBefore, FinancialTransaction::query()->count());

        // Histori tetap terbaca persis seperti sebelum penutupan.
        $this->assertSame($budgetBefore, $budgetService->forProject((int) $project->id, $maker));
        $this->assertSame($outstandingBefore, $invoiceService->outstandingByCurrency((int) $project->id));
        $this->assertSame('Approved', $invoice1->fresh()->status);
        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $invoice1->fresh()->number);
    }

    public function test_tahap7_audit_trail_has_one_row_per_posting_transition(): void
    {
        // Satu baris audit manual per transisi posting; tanpa baris
        // generik dobel dari observer pada transisi yang sama.
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $revision, $item, $maker, $checker] = $this->scenario();
        $invoiceService = app(InvoiceService::class);
        $cashService = app(FinancialTransactionService::class);

        $opname1 = $this->makeApprovedOpname(
            $company, $branch, $project, $item, $maker, '2026-03-01', '2026-03-31', '40.0000', '40.0000',
        );
        $invoice = $invoiceService->createDraft([
            'opname_period_id' => $opname1->id, 'invoice_date' => '2026-04-05',
        ], $maker);
        $request = $invoiceService->submitForApproval((int) $invoice->id, $maker);
        app(ApprovalService::class)->approve($request->id, (int) $checker->id);
        $this->attachBerkas($invoice, 'signed_minutes', $maker);
        $this->attachBerkas($invoice, 'invoice_document', $maker);

        $cashService->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '3000000.00',
        ], $maker);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));
        $lastReceipt = $cashService->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-20', 'amount' => '4600000.00',
        ], $maker);
        $this->assertSame('Paid', $invoice->fresh()->status);

        // Invoice: submitted/approved/paid masing-masing tepat satu;
        // created dari pembuatan Draft adalah satu-satunya baris
        // generik — tanpa `updated` dobel pada transisi mana pun.
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'submitted'));
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'approved'));
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'rejected'));
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'created'));
        $this->assertSame(4, AuditLog::query()
            ->where('auditable_type', Invoice::class)
            ->where('auditable_id', (int) $invoice->id)
            ->count());
        $this->assertSame(1, $this->auditCount(FinancialTransaction::class, (int) $lastReceipt->id, 'created'));

        // Payable lunas sekali bayar: tepat satu `paid`, tanpa
        // `partially_paid`/`updated` pada payable.
        $subPayable = $this->subcontractorPayable($company, $branch, $project, $item, $maker);
        $payableTxn = $cashService->payPayable([
            'payable_id' => $subPayable->id, 'transaction_date' => '2026-05-12', 'amount' => '1500000.00',
        ], $maker);
        $this->assertSame('Paid', $subPayable->fresh()->status);
        $this->assertSame(1, $this->auditCount(Payable::class, (int) $subPayable->id, 'paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $subPayable->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(Payable::class, (int) $subPayable->id, 'updated'));
        $this->assertSame(1, $this->auditCount(FinancialTransaction::class, (int) $payableTxn->id, 'created'));

        // PayrollEntry lunas sekali bayar: tepat satu `paid`.
        $payroll = $this->payrollEntry($company, $branch, $project, $item, $maker);
        $payrollTxn = $cashService->payPayroll([
            'payroll_entry_id' => $payroll->id, 'transaction_date' => '2026-05-13', 'amount' => '800000.00',
        ], $maker);
        $this->assertSame('Paid', $payroll->fresh()->status);
        $this->assertSame(1, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'partially_paid'));
        $this->assertSame(0, $this->auditCount(PayrollEntry::class, (int) $payroll->id, 'updated'));
        $this->assertSame(1, $this->auditCount(FinancialTransaction::class, (int) $payrollTxn->id, 'created'));
    }

    /**
     * @param  list<array{string, string}>  $receipts  Daftar [tanggal, nominal] penerimaan.
     */
    private function driveInvoiceToPaid(OpnamePeriod $opname, string $invoiceDate, User $maker, User $checker, array $receipts): Invoice
    {
        $invoiceService = app(InvoiceService::class);
        $invoice = $invoiceService->createDraft([
            'opname_period_id' => $opname->id,
            'invoice_date' => $invoiceDate,
        ], $maker);
        $request = $invoiceService->submitForApproval((int) $invoice->id, $maker);
        app(ApprovalService::class)->approve($request->id, (int) $checker->id);
        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->attachBerkas($invoice, 'signed_minutes', $maker);
        $this->attachBerkas($invoice, 'invoice_document', $maker);
        foreach ($receipts as [$date, $amount]) {
            app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $invoice->id, 'transaction_date' => $date, 'amount' => $amount,
            ], $maker);
        }
        $this->assertSame('Paid', $invoice->fresh()->status);

        return $invoice->fresh();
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
     * @return Collection<int, FinancialTransaction>
     */
    private function terminReceipts(Invoice $invoice): Collection
    {
        return FinancialTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('category', FinancialTransaction::CATEGORY_TERMIN_RECEIPT)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, FinancialTransaction>  $receipts
     */
    private function allocationSum(Collection $receipts): string
    {
        $total = '0.00';
        foreach ($receipts as $receipt) {
            $total = bcadd($total, (string) $receipt->allocation_amount, 2);
        }

        return bcadd($total, '0', 2);
    }

    private function categoryCount(string $category): int
    {
        return FinancialTransaction::query()->where('category', $category)->count();
    }

    private function registryCount(): int
    {
        return IssuedDocumentNumber::query()->where('document_type', 'INVOICE')->count();
    }

    private function periodFor(Project $project, int $year, int $month): ProjectPeriod
    {
        return ProjectPeriod::query()
            ->where('project_id', $project->id)
            ->where('year', $year)
            ->where('month', $month)
            ->firstOrFail();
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

    private function auditCount(string $modelClass, int $recordId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', $modelClass)
            ->where('auditable_id', $recordId)
            ->where('event', $event)
            ->count();
    }

    /**
     * Proyek contoh Tahap 7: IDR Active, kontrak 100jt retensi 5%
     * jadwal FHO, revisi Approved item A, maker/checker Direksi,
     * rantai approval invoice, periode Mar-Mei 2026 Open.
     *
     * @return array{Company, Branch, Project, Contract, RabRevision, RabItem, User, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => '100000000.00', 'currency_code' => 'IDR', 'retention_percent' => '5.00',
            'retention_release_schedule' => [
                ['stage' => 'FHO', 'percent' => '5.00', 'conditions' => []],
            ],
        ]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_APPROVED,
            'approved_at' => '2026-03-01 09:00:00',
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'code' => 'A001', 'name' => 'Item A',
            'volume' => '100.0000', 'unit_price' => '200000.00', 'currency_code' => 'IDR',
        ]);
        $maker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $maker->assignRole('Direksi');
        $checker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker->assignRole('Direksi');
        $this->useCompanyContext($maker);
        foreach ([3, 4, 5] as $month) {
            $this->periodRow($company, $branch, $project, $month, ProjectPeriod::STATUS_OPEN);
        }
        app(ApprovalConfigService::class)->seedDefault('invoice', (int) $company->id, [
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        return [$company, $branch, $project, $contract, $revision, $item, $maker, $checker];
    }

    private function periodRow(Company $company, Branch $branch, Project $project, int $month, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => $month,
            'status' => $status,
        ]);
    }

    private function makeApprovedOpname(
        Company $company,
        Branch $branch,
        Project $project,
        RabItem $item,
        User $actor,
        string $start,
        string $end,
        string $volume,
        string $cumulativeVolume,
    ): OpnamePeriod {
        return $this->makeOpnameEntry(
            $company, $branch, $project, $item, $actor, $start, $end, $volume, $cumulativeVolume,
            OpnamePeriod::STATUS_APPROVED, ProgressEntry::STATUS_APPROVED,
        );
    }

    private function makeOpnameEntry(
        Company $company,
        Branch $branch,
        Project $project,
        RabItem $item,
        User $actor,
        string $start,
        string $end,
        string $volume,
        ?string $cumulativeVolume,
        string $opnameStatus,
        string $entryStatus,
    ): OpnamePeriod {
        $opname = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'period_start' => $start, 'period_end' => $end, 'status' => $opnameStatus,
        ]);
        $dailyReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'report_date' => $start, 'reported_by' => $actor->id,
        ]);
        ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'daily_report_id' => $dailyReport->id, 'rab_item_id' => $item->id, 'opname_period_id' => $opname->id,
            'measured_by' => $actor->id, 'progress_date' => $start, 'period_volume' => $volume,
            'cumulative_volume' => $cumulativeVolume, 'status' => $entryStatus,
        ]);

        return $opname;
    }

    private function stockMovementOut(Company $company, Branch $branch, Project $project, RabItem $item, User $actor): StockMovement
    {
        return StockMovement::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_item_id' => $item->id,
            'type' => StockMovement::TYPE_OUT,
            'quantity' => '10.0000', 'unit_cost' => '150000.0000',
            'currency_code' => 'IDR', 'movement_date' => '2026-03-12',
            'created_by' => $actor->id,
        ]);
    }

    private function subcontractorPayable(Company $company, Branch $branch, Project $project, RabItem $item, User $actor): Payable
    {
        $subcontractor = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $po = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id,
            'type' => PurchaseOrder::TYPE_SUBCONTRACTOR,
            'supplier_id' => null, 'subcontractor_id' => $subcontractor->id,
            'currency_code' => 'IDR', 'status' => PurchaseOrder::STATUS_ISSUED,
            'issued_by' => $actor->id,
        ]);
        $poLine = PurchaseOrderLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'purchase_order_id' => $po->id, 'rab_item_id' => $item->id,
            'quantity' => '5.0000', 'unit_price' => '300000.00',
        ]);

        return Payable::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'purchase_order_id' => $po->id, 'purchase_order_line_id' => $poLine->id,
            'supplier_id' => null, 'subcontractor_id' => $subcontractor->id,
            'rab_item_id' => $item->id,
            'quantity' => '5.0000', 'unit_price' => '300000.00',
            'currency_code' => 'IDR', 'payable_date' => '2026-03-10',
            'status' => Payable::STATUS_OPEN,
        ]);
    }

    private function payrollEntry(Company $company, Branch $branch, Project $project, RabItem $item, User $actor): PayrollEntry
    {
        // Kewajiban upah lahir lewat service nyata Tahap 6 (periode
        // Maret Open, worker se-scope, RabItem item A) berstatus
        // Open dari default model — pembayaran Finance-nya yang
        // dibuktikan test ini lewat payPayroll.
        $worker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);

        return app(PayrollEntryService::class)->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '800000.00', 'worker_id' => $worker->id,
            'rab_item_id' => $item->id,
        ], $actor);
    }
}
