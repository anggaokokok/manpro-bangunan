<?php

namespace Tests\Feature\Procurement;

use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Contract\Services\ProjectService;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Services\GoodsReceiptService;
use App\Domains\Procurement\Services\MaterialApprovalService;
use App\Domains\Procurement\Services\PayableService;
use App\Domains\Procurement\Services\PurchaseOrderService;
use App\Domains\Procurement\Services\PurchaseRequestService;
use App\Domains\Procurement\Services\StockOpnameService;
use App\Domains\Procurement\Services\StockService;
use Closure;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bukti kriteria selesai Tahap 4 (spec §12) pada satu proyek contoh:
 * rantai MRQ -> submittal material kritis -> PO (dengan gate sebelum
 * nomor) -> penerimaan sebagian bersurat jalan -> stok masuk/keluar/
 * opname -> hutang supplier, ditambah PO subkon -> sertifikasi ->
 * hutang subkon, outsider lintas-scope ditolak, dan proyek Closed
 * menolak seluruh mutasi pengadaan/gudang baru tetapi tetap dapat
 * dibaca historisnya (saldo stok, hutang outstanding, policy view).
 */
class TahapEmpatEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_tahap4_criteria_end_to_end_on_example_project(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'status' => Project::STATUS_ACTIVE, 'currency_code' => 'IDR',
        ]);
        // Periode Open 2026-03 pada hierarki paling spesifik (branch, project)
        // pola PeriodLockTest; tanpa baris ini posting Maret memang harus tertolak.
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'year' => 2026, 'month' => 3, 'status' => 'Open',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'kg']);
        $critical = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
        $regular = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false]);
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $subkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
        $pm = $this->user('Project Manager', $company->id, $branch->id);
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        // (1) RAB contoh berisi item volume '100.0000' (prasyarat data Tahap 2;
        //     alur pengadaan menaut ke item ini, status revisi tidak digerbang).
        $revision = RabRevision::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id, 'status' => 'Approved']);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'unit_id' => $unit->id, 'volume' => '100.0000',
            'unit_price' => '750000.00', 'currency_code' => 'IDR',
        ]);

        // (2) MRQ dari kebutuhan RAB: 100 kg material kritis untuk item tsb,
        //     Submitted (tanpa approval chain — submitalah yang di-approve).
        $pr = app(PurchaseRequestService::class)->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $critical->id, 'rab_item_id' => $item->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
        ], $site);
        $this->assertSame('KNS-JKT-PRJ001-PURCHASE_REQUEST-2026-000001', $pr->number);
        app(PurchaseRequestService::class)->submit($pr->id, $site);
        $prLine = $pr->lines->first();

        // (3) PO kritis DIBUAT sebagai Draft lebih dulu; terbit tanpa submittal
        //     Approved ditolak SEBELUM nomor (gate §5.3/§9.3) — termasuk baris
        //     non-kritis pendamping yang tidak pernah digate.
        $po = app(PurchaseOrderService::class)->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id, 'order_date' => '2026-03-06',
            'lines' => [
                ['material_id' => $critical->id, 'rab_item_id' => $item->id, 'purchase_request_line_id' => $prLine->id, 'quantity' => '60.0000', 'unit_price' => '150000.00'],
                ['material_id' => $regular->id, 'quantity' => '5.0000', 'unit_price' => '25000.00'],
            ],
        ], $site);
        try {
            app(PurchaseOrderService::class)->issue($po->id, $site);
            $this->fail('Terbit tanpa submittal Approved harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('MATERIAL_APPROVAL_REQUIRED', $e->getMessage());
        }
        $this->assertNull($po->fresh()->number);
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'PURCHASE_ORDER')->count());

        // (4) Submittal material kritis dengan sertifikat, diajukan, di-approve
        //     checker (maker != checker lewat ApprovalService existing).
        $ma = app(MaterialApprovalService::class)->create([
            'project_id' => $project->id, 'material_id' => $critical->id,
            'rab_item_id' => $item->id, 'purchase_request_line_id' => $prLine->id,
        ], $site);
        app(MaterialApprovalService::class)->attachCertificate($ma->id,
            UploadedFile::fake()->create('sertifikat-besi.pdf', 120, 'application/pdf'), $site, 'Pabrik Contoh');
        $maRequest = app(MaterialApprovalService::class)->submitForApproval($ma->id, $site);
        app(ApprovalService::class)->approve($maRequest->id, $pm->id);
        $this->assertSame('Approved', $ma->fresh()->status);

        // (5) Terbit kini berhasil: nomor pertama bucket, snapshot IDR 1.000000,
        //     total bcmath 60x150000 + 5x25000.
        $issued = app(PurchaseOrderService::class)->issue($po->id, $site);
        $this->assertSame('KNS-JKT-PRJ001-PURCHASE_ORDER-2026-000001', $issued->number);
        $this->assertSame('1.000000', $issued->exchange_rate_to_project);
        $this->assertSame('9125000.00', $issued->totalAmount());

        // (6) Terima SEBAGIAN (40 dari 60) dengan surat jalan: stok masuk,
        //     hutang supplier timbul 40 x 150000, PO tetap Issued.
        $gr = app(GoodsReceiptService::class)->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10', 'delivery_note_no' => 'SJ-045',
            'lines' => [['purchase_order_line_id' => $issued->lines->first()->id, 'quantity' => '40.0000']],
        ], $site);
        app(GoodsReceiptService::class)->attachDeliveryNote($gr->id,
            UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $site);
        $confirmed = app(GoodsReceiptService::class)->confirm($gr->id, $site);
        $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000001', $confirmed->number);
        $stock = app(StockService::class);
        $this->assertSame('40.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));
        $this->assertSame('150000.0000', $stock->averageCost($project->id, $critical->id, 'IDR'));
        $this->assertSame(['IDR' => '6000000.00'],
            app(PayableService::class)->outstandingByCurrency($project->id, supplierId: $supplier->id));

        // (7) Over-receipt 30 lagi (kumulatif 70 > 60) ditolak sebelum nomor/stok.
        $over = app(GoodsReceiptService::class)->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-11',
            'lines' => [['purchase_order_line_id' => $issued->lines->first()->id, 'quantity' => '30.0000']],
        ], $site);
        app(GoodsReceiptService::class)->attachDeliveryNote($over->id,
            UploadedFile::fake()->create('surat-jalan-2.pdf', 80, 'application/pdf'), $site);
        try {
            app(GoodsReceiptService::class)->confirm($over->id, $site);
            $this->fail('Over-receipt harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_EXCEEDS_PO_QUANTITY', $e->getMessage());
        }
        $this->assertSame(1, GoodsReceipt::query()->where('status', 'Confirmed')->count());
        $this->assertSame('40.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));

        // (8) Keluar ke pekerjaan (RabItem) 15 kg, dinilai rata-rata penerimaan;
        //     lalu opname gudang hitung fisik 24 menghasilkan adjustment -1.
        $out = $stock->issue([
            'project_id' => $project->id, 'material_id' => $critical->id, 'rab_item_id' => $item->id,
            'quantity' => '15.0000', 'currency_code' => 'IDR', 'movement_date' => '2026-03-12',
        ], $site);
        $this->assertSame('150000.0000', $out->unit_cost);
        $this->assertSame('25.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));

        $opname = app(StockOpnameService::class)->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $critical->id, 'currency_code' => 'IDR', 'counted_quantity' => '24.0000']],
        ], $site);
        app(StockOpnameService::class)->finalize($opname->id, $site);
        $this->assertSame('24.0000', $stock->onHandQuantity($project->id, $critical->id, 'IDR'));

        // (9) PO subkon untuk item yang sama (20 dari volume 100 @ 500000)
        //     terbit tanpa submittal material; sertifikasi penuh menimbulkan
        //     hutang subkon dan menyelesaikan PO.
        $subPo = app(PurchaseOrderService::class)->createSubcontractorDraft([
            'project_id' => $project->id, 'subcontractor_id' => $subkon->id, 'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $item->id, 'quantity' => '20.0000', 'unit_price' => '500000.00']],
        ], $site);
        app(PurchaseOrderService::class)->issue($subPo->id, $site);
        $subPayable = app(PayableService::class)->recordSubcontractorCertification(
            $subPo->lines->first()->id, '20.0000', '2026-03-20', $site);
        $this->assertSame('10000000.00', $subPayable->computedAmount());
        $this->assertSame('Completed', $subPo->fresh()->status);
        $this->assertSame(['IDR' => '10000000.00'],
            app(PayableService::class)->outstandingByCurrency($project->id, subcontractorId: $subkon->id));

        // (10) Outsider cabang lain: tidak melihat data proyek ini dan ditolak
        //      menulis (service strict + policy lenient tidak menembus company/
        //      cabang lain pada baca dokumen proyek).
        $outsider = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
        $this->assertFalse($outsider->can('view', $pr));
        $this->assertFalse($outsider->can('view', $issued));
        $this->useCompanyContext($outsider);
        $this->expectException(AuthorizationException::class);
        app(GoodsReceiptService::class)->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-21',
            'lines' => [['purchase_order_line_id' => $issued->lines->first()->id, 'quantity' => '1.0000']],
        ], $outsider);
    }

    /**
     * Penutup brief: proyek contoh kedua ditutup lewat
     * ProjectService::close; seluruh mutasi pengadaan/gudang baru
     * (create MRQ, attach sertifikat, issue PO, confirm penerimaan,
     * issue stok, finalize opname, sertifikasi subkon) ditolak
     * PROJECT_CLOSED oleh service pemiliknya, sedangkan saldo stok
     * historis, hutang outstanding, dan policy view tetap terbaca.
     */
    public function test_closed_project_rejects_new_procurement_mutations_but_allows_reads(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
            'status' => Project::STATUS_ACTIVE, 'currency_code' => 'IDR',
        ]);
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'year' => 2026, 'month' => 3, 'status' => 'Open',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'kg']);
        $regular = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false]);
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $subkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
        // Role ter-seed hanya memegang approvals.requests.approve; grant
        // baca eksplisit agar assertion policy view di bawah menguji
        // policy itu sendiri (scope + Closed), bukan ketiadaan permission.
        $site->givePermissionTo([
            'procurement.purchase-orders.view',
            'procurement.material-approvals.view',
        ]);
        $this->useCompanyContext($site);

        $revision = RabRevision::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id, 'status' => 'Approved']);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'unit_id' => $unit->id, 'volume' => '100.0000',
            'unit_price' => '750000.00', 'currency_code' => 'IDR',
        ]);

        // Persiapan pra-tutup lewat service nyata: PO material terbit +
        // penerimaan 40 terkonfirmasi (stok & hutang historis), GR kedua
        // Draft bersurat jalan, PO Draft kedua, submittal Draft tanpa
        // sertifikat, opname Draft, dan PO subkon terbit.
        $orders = app(PurchaseOrderService::class);
        $po = $orders->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id, 'order_date' => '2026-03-06',
            'lines' => [['material_id' => $regular->id, 'rab_item_id' => $item->id, 'quantity' => '60.0000', 'unit_price' => '150000.00']],
        ], $site);
        $issued = $orders->issue($po->id, $site);
        $poLine = $issued->lines->first();

        $receipts = app(GoodsReceiptService::class);
        $gr = $receipts->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10', 'delivery_note_no' => 'SJ-045',
            'lines' => [['purchase_order_line_id' => $poLine->id, 'quantity' => '40.0000']],
        ], $site);
        $receipts->attachDeliveryNote($gr->id,
            UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $site);
        $receipts->confirm($gr->id, $site);

        $pendingReceipt = $receipts->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-11', 'delivery_note_no' => 'SJ-046',
            'lines' => [['purchase_order_line_id' => $poLine->id, 'quantity' => '10.0000']],
        ], $site);
        $receipts->attachDeliveryNote($pendingReceipt->id,
            UploadedFile::fake()->create('surat-jalan-2.pdf', 80, 'application/pdf'), $site);

        $draftPo = $orders->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id, 'order_date' => '2026-03-06',
            'lines' => [['material_id' => $regular->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
        ], $site);

        $submittal = app(MaterialApprovalService::class)->create([
            'project_id' => $project->id, 'material_id' => $regular->id,
        ], $site);

        $opname = app(StockOpnameService::class)->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $regular->id, 'currency_code' => 'IDR', 'counted_quantity' => '39.0000']],
        ], $site);

        $subPo = $orders->createSubcontractorDraft([
            'project_id' => $project->id, 'subcontractor_id' => $subkon->id, 'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $item->id, 'quantity' => '20.0000', 'unit_price' => '500000.00']],
        ], $site);
        $orders->issue($subPo->id, $site);

        // Tutup proyek lewat ProjectService::close (bukan forceFill).
        // Penutupan Active kini wajib prasyarat final (ruling Task 8):
        // tanam FHO dengan BA usable + as-built; proyek ini tanpa NCR
        // Open dan tanpa retensi tertahan, jadi close lolos.
        $fho = ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'type' => ProjectHandover::TYPE_FHO, 'handover_date' => '2026-05-02', 'recorded_by' => $site->id,
        ]);
        DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'attachable_type' => ProjectHandover::class, 'attachable_id' => $fho->id,
            'type' => 'signed_minutes', 'status' => DocumentAttachment::STATUS_SUBMITTED,
            'uploaded_by' => $site->id,
        ]);
        DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'attachable_type' => Project::class, 'attachable_id' => $project->id,
            'type' => 'other', 'meta' => ['kind' => 'as_built'], 'uploaded_by' => $site->id,
        ]);
        app(ProjectService::class)->close($project->id, $site);
        $this->assertSame(Project::STATUS_CLOSED, $project->fresh()->status);

        $stock = app(StockService::class);
        $this->assertProjectClosed(
            fn () => app(PurchaseRequestService::class)->create([
                'project_id' => $project->id,
                'lines' => [['material_id' => $regular->id, 'rab_item_id' => $item->id, 'quantity' => '10.0000', 'required_date' => '2026-03-05']],
            ], $site),
        );
        $this->assertProjectClosed(
            fn () => app(MaterialApprovalService::class)->attachCertificate($submittal->id,
                UploadedFile::fake()->create('sertifikat-terlambat.pdf', 120, 'application/pdf'), $site, 'Pabrik Contoh'),
        );
        $this->assertProjectClosed(
            fn () => $orders->issue($draftPo->id, $site),
        );
        $this->assertProjectClosed(
            fn () => $receipts->confirm($pendingReceipt->id, $site),
        );
        $this->assertProjectClosed(
            fn () => $stock->issue([
                'project_id' => $project->id, 'material_id' => $regular->id, 'rab_item_id' => $item->id,
                'quantity' => '1.0000', 'currency_code' => 'IDR', 'movement_date' => '2026-03-12',
            ], $site),
        );
        $this->assertProjectClosed(
            fn () => app(StockOpnameService::class)->finalize($opname->id, $site),
        );
        $this->assertProjectClosed(
            fn () => app(PayableService::class)->recordSubcontractorCertification(
                $subPo->lines->first()->id, '1.0000', '2026-03-20', $site),
        );

        // Baca historis tetap utuh: saldo stok pasca-penerimaan,
        // outstanding hutang supplier, subkon masih kosong (sertifikasi
        // ditolak), dan policy view untuk aktor se-scope tetap lolos.
        $this->assertSame('40.0000', $stock->onHandQuantity($project->id, $regular->id, 'IDR'));
        $this->assertSame(['IDR' => '6000000.00'],
            app(PayableService::class)->outstandingByCurrency($project->id, supplierId: $supplier->id));
        $this->assertSame([], app(PayableService::class)->outstandingByCurrency($project->id, subcontractorId: $subkon->id));
        $this->assertTrue($site->can('view', $issued));
        $this->assertTrue($site->can('view', $submittal));
    }

    private function user(string $role, ?int $companyId, ?int $branchId): User
    {
        $user = User::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * Assert satu mutasi ditolak DomainException PROJECT_CLOSED.
     */
    private function assertProjectClosed(Closure $operation): void
    {
        try {
            $operation();
        } catch (DomainException $exception) {
            $this->assertSame('PROJECT_CLOSED', $exception->getMessage());

            return;
        }

        $this->fail('Mutasi pada proyek Closed seharusnya ditolak dengan PROJECT_CLOSED.');
    }
}
