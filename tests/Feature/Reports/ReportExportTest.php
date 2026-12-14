<?php

namespace Tests\Feature\Reports;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Reports\Exports\FinancialTransactionExport;
use App\Domains\Reports\Services\ReportExportService;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Ekspor register kunci (Task 4 Tahap 8): baris ReportExportService
 * adalah satu-satunya sumber untuk Excel dan PDF (tidak ada jalur
 * hitung kedua). Sisa termin ter-pin ruling Oscar P-7: Approved|Paid
 * -> neto - diterima, status lain -> '' (string kosong).
 */
class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_export_contains_fixture_cash_row(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->cashRow($company, $branch, $project, $actor);

        // Kas manual direct_cost 200000.00 IDR proyek fixture tertanggal 2026-05-10 terdaftar.
        $rows = app(ReportExportService::class)->transactionRows($actor, $project->id, '2026-05-01', '2026-05-31');

        $this->assertSame(
            ['tanggal', 'kode_proyek', 'arah', 'kategori', 'nominal', 'mata_uang', 'nominal_mata_uang_proyek', 'mata_uang_proyek', 'referensi', 'lawan_transaksi', 'rab_item_code', 'keterangan'],
            array_keys($rows[0]),
        );
        $this->assertSame('200000.00', $rows[0]['nominal']);
        $this->assertSame('direct_cost', $rows[0]['kategori']);
        $this->assertSame('2026-05-10', $rows[0]['tanggal']);
        $this->assertSame('PRJ001', $rows[0]['kode_proyek']);
        $this->assertSame('', $rows[0]['rab_item_code']);

        // Baca-balik Excel: simpan export ke disk test lalu baca berkas yang sama.
        Storage::fake('local');
        Excel::store(new FinancialTransactionExport(collect($rows)), 'exports/test-kas.xlsx', 'local');
        // API 3.1 nyata: toArray($import, $filePath, $disk) — import null
        // membaca seluruh sheet berkas yang baru disimpan apa adanya.
        $sheet = Excel::toArray(null, 'exports/test-kas.xlsx', 'local');
        $this->assertSame(array_keys($rows[0]), $sheet[0][0]);
        $this->assertSame('200000.00', (string) $sheet[0][1][4]); // baris data pertama, kolom nominal (indeks mengikuti urutan heading Interfaces)
        $this->assertSame('2026-05-10', (string) $sheet[0][1][0]);
    }

    public function test_invoice_and_payable_exports_carry_received_and_remaining_semantics(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(ReportExportService::class);

        // Termin Draft (2026-04-01) dan Approved parsial diterima (2026-04-05),
        // ditambah Paid lunas (2026-04-06). Sisa Draft '' per ruling P-7.
        $this->invoice($company, $branch, $project, [
            'number' => 'INV-DRAFT', 'status' => Invoice::STATUS_DRAFT,
            'invoice_date' => '2026-04-01', 'gross_amount' => '1000000.00',
            'retention_amount' => '0.00', 'net_amount' => '1000000.00',
        ]);
        $approved = $this->invoice($company, $branch, $project, [
            'number' => 'INV-001', 'status' => Invoice::STATUS_APPROVED,
            'invoice_date' => '2026-04-05', 'gross_amount' => '8000000.00',
            'retention_amount' => '400000.00', 'net_amount' => '7600000.00',
        ]);
        $paid = $this->invoice($company, $branch, $project, [
            'number' => 'INV-PAID', 'status' => Invoice::STATUS_PAID,
            'invoice_date' => '2026-04-06', 'gross_amount' => '2000000.00',
            'retention_amount' => '0.00', 'net_amount' => '2000000.00',
        ]);
        $this->allocation($company, $branch, $project, $actor, $approved, null, '3000000.00');
        $this->allocation($company, $branch, $project, $actor, $paid, null, '2000000.00');

        $invoiceRows = $service->invoiceRows($actor, $project->id);

        $this->assertSame(
            ['nomor', 'tanggal', 'kode_proyek', 'status', 'gross', 'retensi', 'neto', 'diterima', 'sisa', 'mata_uang'],
            array_keys($invoiceRows[0]),
        );
        $this->assertSame(['INV-DRAFT', 'INV-001', 'INV-PAID'], array_column($invoiceRows, 'nomor'));

        $receivedApproved = app(InvoiceService::class)->receivedAmount((int) $approved->id);
        $this->assertSame('3000000.00', $receivedApproved);
        $this->assertSame($receivedApproved, $invoiceRows[1]['diterima']);
        $this->assertSame(bcsub('7600000.00', $receivedApproved, 2), $invoiceRows[1]['sisa']);
        $this->assertSame('4600000.00', $invoiceRows[1]['sisa']);

        // Ruling P-7: status selain Approved|Paid -> sisa '' ; Paid lunas -> '0.00'.
        $this->assertSame('', $invoiceRows[0]['sisa']);
        $this->assertSame('2000000.00', $invoiceRows[2]['diterima']);
        $this->assertSame('0.00', $invoiceRows[2]['sisa']);

        // Hutang: Open supplier computed 6000000.00 dengan alokasi payable_payment
        // 2500000.00 -> sisa 3500000.00 (semantik PayableService pemilik).
        $supplier = Supplier::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'SUP-001', 'name' => 'PT Sumber Material',
        ]);
        $po = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'supplier_id' => $supplier->id, 'number' => 'PO-001',
        ]);
        $open = Payable::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'purchase_order_id' => $po->id, 'supplier_id' => $supplier->id, 'subcontractor_id' => null,
            'quantity' => '40.0000', 'unit_price' => '150000.00', 'currency_code' => 'IDR',
            'payable_date' => '2026-03-10', 'status' => Payable::STATUS_OPEN,
        ]);
        Payable::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'purchase_order_id' => $po->id, 'supplier_id' => $supplier->id, 'subcontractor_id' => null,
            'quantity' => '1.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
            'payable_date' => '2026-03-11', 'status' => Payable::STATUS_PAID,
        ]);
        $this->allocation($company, $branch, $project, $actor, null, $open, '2500000.00');

        $payableRows = $service->payableRows($actor, $project->id);

        $this->assertSame(
            ['nomor_po', 'tanggal', 'kode_proyek', 'pihak', 'jenis_pihak', 'nominal', 'mata_uang', 'status', 'sisa'],
            array_keys($payableRows[0]),
        );
        $this->assertSame('PO-001', $payableRows[0]['nomor_po']);
        $this->assertSame('PT Sumber Material', $payableRows[0]['pihak']);
        $this->assertSame('supplier', $payableRows[0]['jenis_pihak']);
        $this->assertSame($open->computedAmount(), $payableRows[0]['nominal']);
        $this->assertSame(bcsub($open->computedAmount(), '2500000.00', 2), $payableRows[0]['sisa']);
        $this->assertSame('3500000.00', $payableRows[0]['sisa']);
        // Status Paid di luar Open|PartiallyPaid -> sisa '0.00' (kunci brief).
        $this->assertSame('0.00', $payableRows[1]['sisa']);
        $this->assertSame('100000.00', $payableRows[1]['nominal']);
        $this->assertSame(Payable::STATUS_PAID, $payableRows[1]['status']);
    }

    public function test_budget_actual_export_rows_match_service_totals(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $revision = $this->approvedRevision($project, $actor);
        $this->rabItem($revision, $project, [
            'code' => 'A001', 'name' => 'Item A', 'volume' => '100.0000', 'unit_price' => '200000.00',
        ]);
        // Overhead proyek level proyek (kas overhead tersimpan pemilik).
        FinancialTransaction::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_OUT, 'category' => FinancialTransaction::CATEGORY_OVERHEAD,
            'transaction_date' => '2026-03-16', 'amount' => '450000.00', 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => '450000.00',
            'recorded_by' => $actor->id,
        ]);

        $serviceResult = app(BudgetActualService::class)->forProject($project->id, $actor);
        $rows = app(ReportExportService::class)->budgetActualRows($project->id, $actor);

        $this->assertSame(
            ['rab_code', 'rab_name', 'budget_amount', 'material_actual_amount', 'subcontractor_actual_amount', 'payroll_actual_amount', 'direct_cash_amount', 'actual_amount', 'variance_amount'],
            array_keys($rows[0]),
        );
        // Satu baris item + TOTAL + OVERHEAD.
        $this->assertCount(3, $rows);
        $this->assertSame($serviceResult['items'][0]['rab_code'], $rows[0]['rab_code']);
        $this->assertSame($serviceResult['items'][0]['budget_amount'], $rows[0]['budget_amount']);
        $this->assertSame($serviceResult['items'][0]['actual_amount'], $rows[0]['actual_amount']);

        $total = $rows[1];
        $this->assertSame('', $total['rab_code']);
        $this->assertSame('TOTAL', $total['rab_name']);
        foreach (['budget_amount', 'material_actual_amount', 'subcontractor_actual_amount', 'payroll_actual_amount', 'direct_cash_amount', 'actual_amount', 'variance_amount'] as $key) {
            $this->assertSame($serviceResult['totals'][$key], $total[$key], $key);
        }

        $overhead = $rows[2];
        $this->assertSame('', $overhead['rab_code']);
        $this->assertSame('OVERHEAD', $overhead['rab_name']);
        $this->assertSame($serviceResult['overhead_amount'], $overhead['actual_amount']);
        $this->assertSame('450000.00', $overhead['actual_amount']);
    }

    public function test_curve_export_unions_planned_and_actual_dates(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $revision = $this->approvedRevision($project, $actor);
        $itemA = $this->rabItem($revision, $project, [
            'code' => 'A001', 'volume' => '100.0000', 'unit_price' => '400000.00', 'weight_percent' => '40.0000',
        ]);
        $itemB = $this->rabItem($revision, $project, [
            'code' => 'B001', 'volume' => '100.0000', 'unit_price' => '600000.00', 'weight_percent' => '60.0000',
        ]);
        $opname1 = $this->opname($project, 'OPN-T401', '2026-03-31', OpnamePeriod::STATUS_APPROVED);
        $opname2 = $this->opname($project, 'OPN-T402', '2026-04-30', OpnamePeriod::STATUS_APPROVED);
        $report = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'reported_by' => $actor->id, 'report_date' => '2026-03-15', 'status' => DailyReport::STATUS_DRAFT,
        ]);
        $this->progressEntry($report, $project, $itemA, $opname1, '50.0000', '2026-03-15', ProgressEntry::STATUS_APPROVED);
        $this->progressEntry($report, $project, $itemB, $opname2, '20.0000', '2026-04-15', ProgressEntry::STATUS_APPROVED);
        $this->plannedPoint($project, $revision, '2026-02-28', '10.000000', '10.000000');
        $this->plannedPoint($project, $revision, '2026-03-31', '15.000000', '25.000000');
        $this->plannedPoint($project, $revision, '2026-04-30', '25.000000', '50.000000');

        $rows = app(ReportExportService::class)->curveRows($project->id, $actor, new DateTimeImmutable('2026-04-30'));

        $this->assertSame(
            ['curve_date', 'cumulative_weight_percent_rencana', 'cumulative_weight_percent_aktual'],
            array_keys($rows[0]),
        );
        $byDate = [];
        foreach ($rows as $row) {
            $byDate[$row['curve_date']] = $row;
        }

        // Union planned+actual terurut; sisi yang tidak ada pada tanggal itu ''.
        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30'], array_keys($byDate));
        $this->assertSame('10.000000', $byDate['2026-02-28']['cumulative_weight_percent_rencana']);
        $this->assertSame('', $byDate['2026-02-28']['cumulative_weight_percent_aktual']);
        $this->assertSame('25.000000', $byDate['2026-03-31']['cumulative_weight_percent_rencana']);
        $this->assertSame('20.0000', $byDate['2026-03-31']['cumulative_weight_percent_aktual']);
        $this->assertSame('50.000000', $byDate['2026-04-30']['cumulative_weight_percent_rencana']);
        $this->assertSame('32.0000', $byDate['2026-04-30']['cumulative_weight_percent_aktual']);
    }

    public function test_export_rows_respect_actor_read_scope(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->cashRow($company, $branch, $project, $actor);

        $otherCompany = Company::factory()->create(['code' => 'OTR']);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id, 'code' => 'SBY']);
        $otherProject = Project::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id, 'code' => 'PRJ999',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        FinancialTransaction::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id, 'project_id' => $otherProject->id,
            'direction' => FinancialTransaction::DIRECTION_OUT, 'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'transaction_date' => '2026-05-11', 'amount' => '777000.00', 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => '777000.00',
            'reference' => 'BKT-LAIN', 'recorded_by' => $actor->id,
        ]);

        $service = app(ReportExportService::class);

        // Filter null: proyek company lain tidak muncul.
        $rows = $service->transactionRows($actor);
        $this->assertNotContains('PRJ999', array_column($rows, 'kode_proyek'));
        $this->assertContains('PRJ001', array_column($rows, 'kode_proyek'));

        // Proyek eksplisit lintas scope -> AuthorizationException.
        try {
            $service->transactionRows($actor, $otherProject->id);
            $this->fail('Harus melempar AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        try {
            $service->invoiceRows($actor, $otherProject->id);
            $this->fail('Harus melempar AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_transaction_export_rejects_inverted_date_range(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        try {
            app(ReportExportService::class)->transactionRows($actor, $project->id, '2026-05-31', '2026-05-01');
            $this->fail('Harus melempar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date_to', $e->errors());
        }
    }

    public function test_transaction_export_rejects_malformed_date_format(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        try {
            app(ReportExportService::class)->transactionRows($actor, $project->id, '2026/05/01', null);
            $this->fail('Harus melempar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date_from', $e->errors());
        }
    }

    public function test_register_pdf_is_binary_pdf_from_same_rows(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->cashRow($company, $branch, $project, $actor);
        $service = app(ReportExportService::class);
        $rows = $service->transactionRows($actor, $project->id, '2026-05-01', '2026-05-31');

        $pdf = $service->pdfForRows('Register Kas', $rows);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertNotSame('', $pdf);

        // Register kosong tetap menghasilkan PDF biner (tabel diganti pesan kosong).
        $this->assertStringStartsWith('%PDF', $service->pdfForRows('Register Kas', []));
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'EXK']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        return [$company, $branch, $project, $actor];
    }

    private function cashRow(Company $company, Branch $branch, Project $project, User $actor): FinancialTransaction
    {
        return FinancialTransaction::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_OUT, 'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'transaction_date' => '2026-05-10', 'amount' => '200000.00', 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => '200000.00',
            'reference' => 'BKT-001', 'counterparty_name' => 'PT Uji', 'notes' => 'Kas fixture',
            'recorded_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(Company $company, Branch $branch, Project $project, array $overrides): Invoice
    {
        // Satu kontrak per proyek (unique project_id): buat sekali, pakai ulang.
        $contract = Contract::query()
            ->withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->first()
            ?? Contract::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            ]);
        $opname = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'number' => 'OPN-'.($overrides['number'] ?? 'X').'-'.uniqid(),
            'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => OpnamePeriod::STATUS_APPROVED,
        ]);

        return Invoice::factory()->create(array_merge([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'contract_id' => $contract->id, 'opname_period_id' => $opname->id,
            'currency_code' => 'IDR',
            'retention_percent_snapshot' => '5.00', 'contract_current_value_snapshot' => '100000000.00',
        ], $overrides));
    }

    /**
     * Baris kas alokasi fixture: termin_receipt tertaut invoice, atau
     * payable_payment tertaut payable (pola field pemiliknya).
     */
    private function allocation(Company $company, Branch $branch, Project $project, User $actor, ?Invoice $invoice, ?Payable $payable, string $amount): FinancialTransaction
    {
        return FinancialTransaction::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'direction' => $invoice !== null ? FinancialTransaction::DIRECTION_IN : FinancialTransaction::DIRECTION_OUT,
            'category' => $invoice !== null
                ? FinancialTransaction::CATEGORY_TERMIN_RECEIPT
                : FinancialTransaction::CATEGORY_PAYABLE_PAYMENT,
            'transaction_date' => '2026-04-10', 'amount' => $amount, 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => $amount,
            'allocation_amount' => $amount, 'allocation_currency_code' => 'IDR',
            'invoice_id' => $invoice?->id, 'payable_id' => $payable?->id,
            'recorded_by' => $actor->id,
        ]);
    }

    private function approvedRevision(Project $project, User $actor): RabRevision
    {
        return RabRevision::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'status' => RabRevision::STATUS_APPROVED,
            'approved_by' => (int) $actor->id,
            'approved_at' => '2026-03-01 09:00:00',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rabItem(RabRevision $revision, Project $project, array $overrides = []): RabItem
    {
        return RabItem::factory()->create(array_merge([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => (int) $revision->id,
            'currency_code' => 'IDR',
        ], $overrides));
    }

    private function opname(Project $project, string $number, string $periodEnd, string $status): OpnamePeriod
    {
        return OpnamePeriod::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'number' => $number,
            'period_start' => '2026-01-01',
            'period_end' => $periodEnd,
            'status' => $status,
        ]);
    }

    private function progressEntry(
        DailyReport $report,
        Project $project,
        RabItem $item,
        OpnamePeriod $opname,
        string $periodVolume,
        string $progressDate,
        string $status,
    ): ProgressEntry {
        return ProgressEntry::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'daily_report_id' => (int) $report->id,
            'rab_item_id' => (int) $item->id,
            'opname_period_id' => (int) $opname->id,
            'measured_by' => (int) $report->reported_by,
            'progress_date' => $progressDate,
            'period_volume' => $periodVolume,
            'status' => $status,
        ]);
    }

    private function plannedPoint(Project $project, RabRevision $revision, string $curveDate, string $daily, string $cumulative): ScheduleCurvePoint
    {
        return ScheduleCurvePoint::create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => (int) $revision->id,
            'curve_date' => $curveDate,
            'daily_weight_percent' => $daily,
            'cumulative_weight_percent' => $cumulative,
        ]);
    }
}
