<?php

namespace Tests\Feature\Reports;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Contract\Services\ProjectHandoverService;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\FieldHR\Services\PayrollEntryService;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Notifications\Contracts\WhatsAppGateway;
use App\Domains\Notifications\Drivers\FakeWhatsAppGateway;
use App\Domains\Notifications\Mail\ApprovalSlaBreachedMail;
use App\Domains\Notifications\Mail\GuaranteeExpiringMail;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Services\AccountingExportService;
use App\Domains\Notifications\Services\NotificationScanService;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Services\PayableService;
use App\Domains\Reports\Exports\FinancialTransactionExport;
use App\Domains\Reports\Services\DashboardService;
use App\Domains\Reports\Services\OwnerReportService;
use App\Domains\Reports\Services\ReportExportService;
use App\Domains\Reports\Services\SCurveService;
use Database\Seeders\RolesPermissionsSeeder;
use DateTimeImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Bukti kriteria Tahap 8 (Task 11): ketujuh alur §9 dirantai
 * end-to-end pada satu proyek contoh lewat service pemiliknya —
 * kurva/deviasi, dashboard/owner, ekspor Excel/PDF/jurnal,
 * notifikasi SLA/jaminan, hardening submit ganda, lalu penutupan
 * PHO/FHO sampai Closed. Tidak ada kode aplikasi baru di task ini;
 * bila rantai putus, kegagalan di sini adalah temuan integrasi.
 *
 * Angka tangan fixture (dinyatakan persis di assertion):
 *   - Item A vol 100 @200000.00 (bobot 40.0000), Item B vol 100
 *     @300000.00 (bobot 60.0000); total budget RAB 50000000.00.
 *   - Rencana snapshot: Feb 10.000000 / Mar 25.000000 / Apr
 *     50.000000 (kumulatif).
 *   - Opname A Mar Approved period 50.0000 -> fisik A 50.0000% ->
 *     kontribusi 20.0000. Opname B Apr Approved period 20.0000 ->
 *     fisik B 20.0000% -> kontribusi 12.0000. Aktual Apr =
 *     32.0000; varian jadwal Apr = 32.0000 - 50.0000 = '-18.0000'.
 *   - Invoice A: gross 10000000.00, retensi 5% = 500000.00, neto
 *     9500000.00, diterima penuh -> Paid.
 *   - Komponen actual A: material 1500000.00 + subkon payable
 *     Open 1500000.00 + upah Open 800000.00 + kas direct 200000.00
 *     = 4000000.00; total proyek actual 4000000.00, varian biaya
 *     50000000.00 - 4000000.00 = 46000000.00.
 *   - Kontrak 10000000.00, jadwal retensi PHO 2.00% (cap
 *     200000.00) + FHO 3.00% (cap 300000.00) = persis tertahan
 *     500000.00, sehingga pelepasan PHO tepat cap dan FHO sampai
 *     sisa 0.00 keduanya koheren dengan plafon tertahan.
 *
 * Urutan fase: Fase 6 (submit ganda) dijalankan SEBELUM Fase 5
 * (penutupan) sesuai ruling P-12 — sesudah proyek Closed gerbang
 * PROJECT_CLOSED pemilik subjek dapat mengaburkan sebab penolakan
 * guard pending; bukti yang dikunci tetap tepat satu Pending +
 * APPROVAL_ALREADY_PENDING.
 */
class TahapDelapanEndToEndTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_tahap8_all_seven_flows_and_closeout_end_to_end(): void
    {
        // ---------- Fase 1: proyek contoh lewat service pemilik ----------
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $revision, $itemA, $itemB, $maker, $checker, $pm]
            = $this->scenario();
        $invoiceNumber = 'KNS-JKT-PRJ001-INVOICE-2026-000001';

        $this->assertSame('40.0000', bcadd($itemA->fresh()->weight_percent, '0', 4));
        $this->assertSame('60.0000', bcadd($itemB->fresh()->weight_percent, '0', 4));

        // Opname Approved Mar (A 50) + Apr (B 20) mengikuti pola
        // fixture TahapTujuhEndToEndTest: gerbang opname dibuktikan
        // suite Tahap 5/6; rantai sesudahnya di sini lewat service
        // Finance nyata. Kurva rencana adalah snapshot tersimpan.
        $opnameA = $this->makeApprovedOpname(
            $company, $branch, $project, $itemA, $maker, '2026-03-01', '2026-03-31', '50.0000', '50.0000',
        );
        $this->makeApprovedOpname(
            $company, $branch, $project, $itemB, $maker, '2026-04-01', '2026-04-30', '20.0000', '20.0000',
        );
        $this->plannedPoint($project, $revision, '2026-02-28', '10.000000', '10.000000');
        $this->plannedPoint($project, $revision, '2026-03-31', '15.000000', '25.000000');
        $this->plannedPoint($project, $revision, '2026-04-30', '25.000000', '50.000000');

        // Termin sampai Paid lewat InvoiceService nyata:
        // gross 10000000.00, retensi 500000.00, neto 9500000.00.
        $invoiceService = app(InvoiceService::class);
        $cashService = app(FinancialTransactionService::class);
        $invoice = $invoiceService->createDraft([
            'opname_period_id' => $opnameA->id,
            'invoice_date' => '2026-04-05',
        ], $maker);
        $this->assertSame('10000000.00', $invoice->gross_amount);
        $this->assertSame('500000.00', $invoice->retention_amount);
        $this->assertSame('9500000.00', $invoice->net_amount);
        $request = $invoiceService->submitForApproval((int) $invoice->id, $maker);
        $this->assertSame($invoiceNumber, $invoice->fresh()->number);
        app(ApprovalService::class)->approve($request->id, (int) $checker->id);
        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->attachBerkas($invoice, 'signed_minutes', $maker);
        $this->attachBerkas($invoice, 'invoice_document', $maker);
        $cashService->receiveInvoicePayment([
            'invoice_id' => $invoice->id, 'transaction_date' => '2026-04-10', 'amount' => '9500000.00',
        ], $maker);
        $this->assertSame('Paid', $invoice->fresh()->status);

        // Hutang/upah + komponen actual item A (pola Tahap 7):
        // material out, payable subkon Open, upah Open (service
        // nyata), kas manual direct_cost.
        $this->stockMovementOut($company, $branch, $project, $itemA, $maker);
        $payable = $this->subcontractorPayable($company, $branch, $project, $itemA, $maker);
        $this->assertSame('1500000.00', $payable->computedAmount());
        $payroll = $this->payrollEntry($company, $branch, $project, $itemA, $maker);
        $this->assertSame('800000.00', $payroll->fresh()->amount);
        $cashService->createManual([
            'project_id' => (int) $project->id,
            'transaction_date' => '2026-03-15',
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'amount' => '200000.00',
            'rab_item_id' => (int) $itemA->id,
        ], $maker);

        // Jaminan ExpiringSoon pada asOf scan 2026-06-15 (+30 hari).
        $guarantee = ContractGuarantee::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'contract_id' => $contract->id, 'expires_on' => '2026-07-15',
        ]);
        $this->assertSame('ExpiringSoon', $guarantee->guaranteeStatus(new DateTimeImmutable('2026-06-15')));

        // Approval pending breached: revisi kedua diajukan lewat
        // ApprovalService nyata (rantai Direksi), lalu
        // submitted_at digeser mundur sebagai penuaan fixture
        // (pola NotificationScanTest) agar breached pada asOf scan.
        $revision2 = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);
        $breached = app(ApprovalService::class)->submit(
            RabRevision::class, (int) $revision2->id, 'rab_revision', (int) $maker->id,
        );
        $breached->forceFill(['submitted_at' => '2026-06-12 12:00:00'])->saveQuietly();
        $this->assertSame(
            1,
            ApprovalRequest::query()->where('subject_id', $revision2->id)
                ->where('status', ApprovalRequest::STATUS_PENDING)->count(),
        );

        // ---------- Fase 2: kurva/deviasi + dashboard + owner ----------
        $asOf = new DateTimeImmutable('2026-04-30');
        $curve = app(SCurveService::class)->forProject((int) $project->id, $maker, $asOf);
        $this->assertSame('50.0000', $curve['deviation']['planned_cumulative_percent']);
        $this->assertSame('32.0000', $curve['deviation']['actual_cumulative_percent']);
        $this->assertSame('-18.0000', $curve['deviation']['schedule_variance_percent']);
        $this->assertSame('46000000.00', $curve['deviation']['cost_variance_amount']);
        $this->assertSame(['2026-03-31', '2026-04-30'], array_column($curve['actual'], 'curve_date'));
        $this->assertSame(['20.0000', '32.0000'], array_column($curve['actual'], 'cumulative_weight_percent'));

        $summary = app(DashboardService::class)->summary($maker, $asOf);
        $this->assertSame(
            ['as_of', 'active_project_count', 'contract_value_by_currency', 'cash_in_current_month_by_currency', 'receivable_by_currency', 'payable_by_currency', 'pending_approval_count'],
            array_keys($summary),
        );
        $this->assertSame('2026-04-30', $summary['as_of']);
        $this->assertSame(1, $summary['active_project_count']);
        $this->assertSame(['IDR' => '10000000.00'], $summary['contract_value_by_currency']);
        $this->assertSame(['IDR' => '9500000.00'], $summary['cash_in_current_month_by_currency']);
        // Invoice Paid tidak masuk populasi piutang (hanya Approved):
        // cocok persis outstanding service pemiliknya.
        $this->assertSame([], $summary['receivable_by_currency']);
        $this->assertSame([], $invoiceService->outstandingByCurrency((int) $project->id));
        $this->assertSame(['IDR' => '1500000.00'], $summary['payable_by_currency']);
        $this->assertSame(
            ['IDR' => '1500000.00'],
            app(PayableService::class)->outstandingByCurrency((int) $project->id),
        );
        $this->assertSame(1, $summary['pending_approval_count']);
        $this->assertGreaterThanOrEqual(1, $summary['pending_approval_count']);

        $attention = app(DashboardService::class)->attentionProjects($maker, $asOf);
        $this->assertCount(1, $attention);
        $this->assertSame((int) $project->id, $attention[0]['project_id']);
        $this->assertSame('PRJ001', $attention[0]['project_code']);
        $this->assertSame('-18.0000', $attention[0]['schedule_variance_percent']);
        $this->assertSame('32.0000', $attention[0]['actual_cumulative_percent']);
        $this->assertSame('46000000.00', $attention[0]['cost_variance_amount']);
        $this->assertSame($invoiceNumber, $attention[0]['last_invoice_number']);
        $this->assertSame('2026-04-05', $attention[0]['last_invoice_date']);
        $this->assertSame(1, $attention[0]['pending_approval_count']);

        $owner = app(OwnerReportService::class)->forProject((int) $project->id, $maker, $asOf);
        $this->assertSame('9500000.00', $owner['termin_received_total']);
        $this->assertSame('500000.00', $owner['retention_held_amount']);
        $this->assertSame('0.00', $owner['retention_released_amount']);
        $this->assertSame('500000.00', $owner['retention_outstanding_amount']);
        $this->assertSame('46000000.00', $owner['budget_actual_totals']['variance_amount']);
        $this->assertSame('4000000.00', $owner['budget_actual_totals']['actual_amount']);

        // ---------- Fase 3: ekspor Excel/PDF + jurnal CSV ----------
        $export = app(ReportExportService::class);
        $rows = $export->transactionRows($maker, (int) $project->id, '2026-03-01', '2026-06-30');
        $this->assertSame(['direct_cost', 'termin_receipt'], array_column($rows, 'kategori'));
        $terminRow = $rows[1];
        $this->assertSame('2026-04-10', $terminRow['tanggal']);
        $this->assertSame('9500000.00', $terminRow['nominal']);
        $this->assertSame('9500000.00', $terminRow['nominal_mata_uang_proyek']);

        Storage::fake('local');
        Excel::store(new FinancialTransactionExport(collect($rows)), 'exports/tahap8-kas.xlsx', 'local');
        $sheet = Excel::toArray(null, 'exports/tahap8-kas.xlsx', 'local');
        $this->assertSame(array_keys($rows[0]), $sheet[0][0]);
        $this->assertSame('9500000.00', (string) $sheet[0][2][4]);
        $this->assertSame('termin_receipt', (string) $sheet[0][2][3]);

        $pdf = $export->pdfForRows('Register Kas', $rows);
        $this->assertStringStartsWith('%PDF', $pdf);

        $journalCsv = app(AccountingExportService::class)
            ->journalCsv((int) $project->id, '2026-03-01', '2026-06-30', $maker);
        $lines = array_map('str_getcsv', explode("\n", trim($journalCsv)));
        $journalTermin = null;
        foreach ($lines as $line) {
            if (($line[2] ?? null) === 'termin_receipt') {
                $journalTermin = $line;
            }
        }
        $this->assertNotNull($journalTermin);
        $this->assertSame(['1101', '4101'], [$journalTermin[3], $journalTermin[4]]);
        $this->assertSame('9500000.00', $journalTermin[5]);
        $this->assertSame('9500000.00', $journalTermin[6]);
        $this->assertSame('IDR', $journalTermin[7]);

        // ---------- Fase 4: notifikasi SLA/jaminan + gateway gagal ----------
        $this->runNotificationPhase($breached, $guarantee, $invoice, $payable, $project);

        // ---------- Fase 6 (sebelum Fase 5, ruling P-12): submit ganda ----------
        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->submit(
                RabRevision::class, (int) $revision2->id, 'rab_revision', (int) $maker->id,
            ),
            'APPROVAL_ALREADY_PENDING',
        );
        $this->assertSame(
            1,
            ApprovalRequest::query()->where('subject_type', RabRevision::class)
                ->where('subject_id', $revision2->id)
                ->where('status', ApprovalRequest::STATUS_PENDING)->count(),
        );
        $this->assertSame(
            1,
            ApprovalRequest::query()->where('subject_type', RabRevision::class)
                ->where('subject_id', $revision2->id)->count(),
        );

        // ---------- Fase 5: PHO -> retensi -> FHO -> Closed ----------
        $this->runCloseoutPhase($project, $contract, $maker);
    }

    /**
     * Fase 4: scan SLA dengan gateway WA difailkan sekali (scan
     * tetap sukses, failed tercatat, record bisnis tak berubah),
     * scan ulang mengirim WA yang sama dengan sukses, lalu scan
     * jaminan ExpiringSoon ke PM.
     */
    private function runNotificationPhase(
        ApprovalRequest $breached,
        ContractGuarantee $guarantee,
        Invoice $invoice,
        Payable $payable,
        Project $project,
    ): void {
        // Potret bisnis sebelum kegagalan gateway disuntikkan.
        $cashCountBefore = FinancialTransaction::query()->count();
        $this->assertSame('Paid', $invoice->fresh()->status);
        $this->assertSame(Payable::STATUS_OPEN, $payable->fresh()->status);
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);

        Mail::fake();
        config([
            'manpro.approval_sla_hours' => 48,
            'manpro.whatsapp_sla_phones' => ['Direksi' => '081234567890'],
        ]);
        $fake = new FakeWhatsAppGateway;
        $fake->failNextWith('gateway down');
        app()->instance(WhatsAppGateway::class, $fake);

        $asOf = new DateTimeImmutable('2026-06-15 12:00:00');
        $scan = app(NotificationScanService::class);

        $failedScan = $scan->scanApprovalSla($asOf);
        $this->assertGreaterThanOrEqual(1, $failedScan['failed']);
        $this->assertSame(1, $failedScan['scanned']);
        $this->assertSame([], $fake->sent);
        // Email tetap terkirim ke penerima unik (maker + checker
        // Direksi) sebelum WA dicoba; log WA failed tercatat.
        $this->assertSame(2, $failedScan['sent']);
        Mail::assertQueuedCount(2);
        Mail::assertQueued(
            ApprovalSlaBreachedMail::class,
            static fn (ApprovalSlaBreachedMail $mail): bool => $mail->hasTo('checker@contoh.test'),
        );
        $this->assertDatabaseHas('notification_logs', [
            'channel' => NotificationLog::CHANNEL_WHATSAPP,
            'status' => NotificationLog::STATUS_FAILED,
            'recipient' => '081234567890',
            'subject_type' => ApprovalRequest::class,
            'subject_id' => $breached->id,
        ]);
        $this->assertDatabaseHas('notification_logs', [
            'channel' => NotificationLog::CHANNEL_EMAIL,
            'status' => NotificationLog::STATUS_SENT,
            'recipient' => 'checker@contoh.test',
            'type' => NotificationLog::TYPE_APPROVAL_SLA_BREACHED,
        ]);

        // Kegagalan gateway tidak mengubah record bisnis apa pun.
        $this->assertSame($cashCountBefore, FinancialTransaction::query()->count());
        $this->assertSame('Paid', $invoice->fresh()->status);
        $this->assertSame(Payable::STATUS_OPEN, $payable->fresh()->status);
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $breached->fresh()->status);
        $this->assertSame('2026-07-15', $guarantee->fresh()->expires_on->format('Y-m-d'));

        // Scan ulang: email ter-dedup (skipped), WA yang gagal
        // sebelumnya dicoba ulang dan sukses — tepat satu pesan.
        $retry = $scan->scanApprovalSla($asOf);
        $this->assertSame(1, $retry['sent']);
        $this->assertSame(2, $retry['skipped']);
        $this->assertSame(0, $retry['failed']);
        $this->assertCount(1, $fake->sent);
        $this->assertSame('081234567890', $fake->sent[0]['to']);
        $this->assertStringContainsString('Pengingat SLA', $fake->sent[0]['message']);
        $this->assertStringContainsString((string) $breached->id, $fake->sent[0]['message']);

        // Jaminan ExpiringSoon -> log email ke PM proyek.
        $guaranteeScan = $scan->scanGuarantees($asOf);
        $this->assertSame(['scanned' => 1, 'sent' => 1, 'skipped' => 0, 'failed' => 0], $guaranteeScan);
        Mail::assertQueued(
            GuaranteeExpiringMail::class,
            static fn (GuaranteeExpiringMail $mail): bool => $mail->hasTo('pm@contoh.test')
                && $mail->status === 'ExpiringSoon'
                && (int) $mail->guarantee->getKey() === (int) $guarantee->id,
        );
        $guaranteeLog = NotificationLog::query()
            ->where('subject_type', ContractGuarantee::class)
            ->where('subject_id', $guarantee->id)
            ->firstOrFail();
        $this->assertSame(NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON, $guaranteeLog->type);
        $this->assertSame(NotificationLog::STATUS_SENT, $guaranteeLog->status);
        $this->assertSame('pm@contoh.test', $guaranteeLog->recipient);
        $this->assertSame('2026-07-15', $guaranteeLog->payload['expires_on'] ?? null);
    }

    /**
     * Fase 5: PHO (BA fake) -> lepas retensi PHO tepat cap 200000.00
     * -> FHO -> lepas FHO 300000.00 sampai sisa 0.00 -> as-built ->
     * finalClose Closed; mutasi baru ditolak PROJECT_CLOSED dan
     * bacaan historis tetap bisa.
     */
    private function runCloseoutPhase(Project $project, Contract $contract, User $maker): void
    {
        $handover = app(ProjectHandoverService::class);
        $cashService = app(FinancialTransactionService::class);

        $pho = $handover->recordPho(
            (int) $project->id, '2026-05-01', $this->file('ba-pho.pdf'), $maker, 'BA serah terima sementara',
        );
        $this->assertSame(ProjectHandover::TYPE_PHO, $pho->type);

        $phoRelease = $cashService->releaseRetention([
            'project_id' => (int) $project->id, 'contract_id' => (int) $contract->id,
            'transaction_date' => '2026-05-01', 'amount' => '200000.00', 'retention_stage' => 'PHO',
        ], $maker);
        $this->assertSame('200000.00', $phoRelease->amount_project_currency);
        $this->assertSame('PHO', $phoRelease->retention_stage);

        $midReport = app(OwnerReportService::class)->forProject(
            (int) $project->id, $maker, new DateTimeImmutable('2026-05-31'),
        );
        $this->assertSame('200000.00', $midReport['retention_released_amount']);
        $this->assertSame('300000.00', $midReport['retention_outstanding_amount']);

        $fho = $handover->recordFho((int) $project->id, '2026-05-02', $this->file('ba-fho.pdf'), $maker);
        $this->assertSame(ProjectHandover::TYPE_FHO, $fho->type);

        $fhoRelease = $cashService->releaseRetention([
            'project_id' => (int) $project->id, 'contract_id' => (int) $contract->id,
            'transaction_date' => '2026-05-02', 'amount' => '300000.00', 'retention_stage' => 'FHO',
        ], $maker);
        $this->assertSame('300000.00', $fhoRelease->amount_project_currency);

        $asBuilt = $handover->attachAsBuilt(
            (int) $project->id, $this->file('as-built.pdf'), 'Gambar akhir proyek', $maker,
        );
        $this->assertSame(['kind' => 'as_built'], $asBuilt->meta);

        $closed = $handover->finalClose((int) $project->id, $maker);
        $this->assertSame(Project::STATUS_CLOSED, $closed->status);
        $this->assertSame(Project::STATUS_CLOSED, $project->fresh()->status);

        // Sesudah Closed: kas manual, pelepasan retensi baru, dan
        // attach BA/as-built baru semuanya PROJECT_CLOSED tanpa
        // tulisan baru.
        $cashCount = FinancialTransaction::query()->count();
        $attachmentCount = DocumentAttachment::query()->count();
        $this->assertDomainCode(fn () => $cashService->createManual([
            'project_id' => (int) $project->id, 'transaction_date' => '2026-06-10',
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST, 'amount' => '1000.00',
        ], $maker), 'PROJECT_CLOSED');
        $this->assertDomainCode(fn () => $cashService->releaseRetention([
            'project_id' => (int) $project->id, 'contract_id' => (int) $contract->id,
            'transaction_date' => '2026-06-10', 'amount' => '0.01', 'retention_stage' => 'FHO',
        ], $maker), 'PROJECT_CLOSED');
        $this->assertDomainCode(
            fn () => $handover->recordPho((int) $project->id, '2026-06-10', $this->file('ba-baru.pdf'), $maker),
            'PROJECT_CLOSED',
        );
        $this->assertDomainCode(
            fn () => $handover->attachAsBuilt((int) $project->id, $this->file('as-built-baru.pdf'), 'Baru', $maker),
            'PROJECT_CLOSED',
        );
        $this->assertSame($cashCount, FinancialTransaction::query()->count());
        $this->assertSame($attachmentCount, DocumentAttachment::query()->count());

        // Bacaan historis tetap terbaca persis: owner report dengan
        // retensi terlepas penuh, kurva dengan deviasi yang sama;
        // dashboard tetap dapat dipanggil (proyek Closed keluar
        // dari populasi Active sesuai semantik Task 2).
        $historical = app(OwnerReportService::class)->forProject(
            (int) $project->id, $maker, new DateTimeImmutable('2026-05-31'),
        );
        $this->assertSame('9500000.00', $historical['termin_received_total']);
        $this->assertSame('500000.00', $historical['retention_released_amount']);
        $this->assertSame('0.00', $historical['retention_outstanding_amount']);

        $curve = app(SCurveService::class)->forProject(
            (int) $project->id, $maker, new DateTimeImmutable('2026-04-30'),
        );
        $this->assertSame('32.0000', $curve['deviation']['actual_cumulative_percent']);
        $this->assertSame('-18.0000', $curve['deviation']['schedule_variance_percent']);

        $summaryAfterClose = app(DashboardService::class)->summary(
            $maker, new DateTimeImmutable('2026-04-30'),
        );
        $this->assertSame(0, $summaryAfterClose['active_project_count']);
    }

    private function file(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 120, 'application/pdf');
    }

    private function attachBerkas(Invoice $invoice, string $type, User $actor): void
    {
        app(InvoiceService::class)->attachBerkas(
            (int) $invoice->id,
            $type,
            $this->file($type.'.pdf'),
            $actor,
            'Owner Representative',
        );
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

    /**
     * Proyek contoh Tahap 8: kontrak 10000000.00 jadwal PHO/FHO
     * 2.00/3.00, revisi Approved item A (200000.00) + B
     * (300000.00), maker/checker Direksi, PM terpisah, periode
     * Mar-Jun 2026 Open, rantai invoice + rab_revision Direksi.
     *
     * @return array{Company, Branch, Project, Contract, RabRevision, RabItem, RabItem, User, User, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'name' => 'PT Pemberi Kerja',
        ]);
        $maker = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'email' => 'maker@contoh.test',
        ]);
        $maker->assignRole('Direksi');
        $checker = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'email' => 'checker@contoh.test',
        ]);
        $checker->assignRole('Direksi');
        $pm = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'email' => 'pm@contoh.test', 'is_active' => true,
        ]);
        $pm->assignRole('Project Manager');
        $this->useCompanyContext($maker);

        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'client_id' => $client->id, 'project_manager_id' => $pm->id,
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => '10000000.00', 'currency_code' => 'IDR', 'retention_percent' => '5.00',
            'retention_release_schedule' => [
                ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
                ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []],
            ],
        ]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_APPROVED,
            'approved_at' => '2026-03-01 09:00:00',
        ]);
        $itemA = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'code' => 'A001', 'name' => 'Item A',
            'volume' => '100.0000', 'unit_price' => '200000.00', 'currency_code' => 'IDR',
            'weight_percent' => '40.0000',
        ]);
        $itemB = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'code' => 'B001', 'name' => 'Item B',
            'volume' => '100.0000', 'unit_price' => '300000.00', 'currency_code' => 'IDR',
            'weight_percent' => '60.0000',
        ]);
        foreach ([3, 4, 5, 6] as $month) {
            ProjectPeriod::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'year' => 2026, 'month' => $month,
                'status' => ProjectPeriod::STATUS_OPEN,
            ]);
        }
        $config = app(ApprovalConfigService::class);
        $config->seedDefault('invoice', (int) $company->id, [
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);
        $config->seedDefault('rab_revision', (int) $company->id, [
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        return [$company, $branch, $project, $contract, $revision, $itemA, $itemB, $maker, $checker, $pm];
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
            'daily_report_id' => $dailyReport->id, 'rab_item_id' => $item->id,
            'opname_period_id' => $opname->id,
            'measured_by' => $actor->id, 'progress_date' => $start, 'period_volume' => $volume,
            'cumulative_volume' => $cumulativeVolume, 'status' => ProgressEntry::STATUS_APPROVED,
        ]);

        return $opname;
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
