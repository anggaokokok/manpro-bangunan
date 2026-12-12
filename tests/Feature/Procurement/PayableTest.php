<?php

namespace Tests\Feature\Procurement;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Services\GoodsReceiptService;
use App\Domains\Procurement\Services\PayableService;
use App\Domains\Procurement\Services\PurchaseOrderService;
use App\Domains\Procurement\Services\StockService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class PayableTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_payable_arises_from_confirmed_receipt_in_same_transaction(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);

        $gr = app(GoodsReceiptService::class)->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '40.0000']],
        ], $actor);
        app(GoodsReceiptService::class)->attachDeliveryNote(
            $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        $confirmed = app(GoodsReceiptService::class)->confirm($gr->id, $actor);
        $grLine = $confirmed->lines()->sole();

        $payables = Payable::query()->where('goods_receipt_line_id', $grLine->id)->get();
        $this->assertCount(1, $payables);
        $payable = $payables->first();
        $this->assertSame('Open', $payable->status);
        // 40 x 150000.00 menurut computedAmount() turunan, tanpa kolom nominal.
        $this->assertSame('6000000.00', $payable->computedAmount());
        $this->assertSame('2026-03-10', $payable->payable_date->format('Y-m-d'));
        $this->assertSame('40.0000', (string) $payable->quantity);
        $this->assertSame('150000.00', (string) $payable->unit_price);
        $this->assertSame('IDR', $payable->currency_code);
        $this->assertSame((int) $po->id, (int) $payable->purchase_order_id);
        $this->assertSame((int) $line->id, (int) $payable->purchase_order_line_id);
        $this->assertSame((int) $supplier->id, (int) $payable->supplier_id);
        $this->assertNull($payable->subcontractor_id);
        $this->assertNull($payable->rab_item_id);
        $this->assertSame((int) $project->id, (int) $payable->project_id);

        $this->assertSame(['IDR' => '6000000.00'],
            app(PayableService::class)->outstandingByCurrency($project->id, supplierId: $supplier->id));

        // Perilaku confirm() Task 7 tidak berubah selain hutang:
        // nomor/stok/status identik.
        $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000001', $confirmed->number);
        $this->assertSame('Confirmed', $confirmed->status);
        $this->assertSame('40.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('Issued', $po->fresh()->status);
    }

    public function test_subcontractor_payable_arises_on_certification_and_completes_po(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedSubcontractorPo($company, $branch, $project, $unit, $actor, $subcontractor, '20.0000');
        $this->openPeriod($company, $branch, $project, 2026, 3);

        // PO subkon Issued satu baris 20.0000 @ '500000.00', periode Open 2026-03.
        $payable = app(PayableService::class)->recordSubcontractorCertification(
            $line->id, '20.0000', '2026-03-20', $actor);
        $this->assertSame('Open', $payable->status);
        $this->assertNull($payable->goods_receipt_line_id);
        $this->assertSame('10000000.00', $payable->computedAmount());
        $this->assertSame('Completed', $po->fresh()->status);
        $this->assertSame('20.0000', (string) $line->fresh()->certified_quantity);
        $this->assertSame((int) $subcontractor->id, (int) $payable->subcontractor_id);
        $this->assertNull($payable->supplier_id);
        $this->assertSame('2026-03-20', $payable->payable_date->format('Y-m-d'));
        $this->assertSame(['IDR' => '10000000.00'],
            app(PayableService::class)->outstandingByCurrency($project->id, subcontractorId: $subcontractor->id));

        // Sertifikasi kedua untuk baris yang sama: sisa nol ->
        // SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY, tidak ada Payable baru.
        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '1.0000', '2026-03-21', $actor);
            $this->fail('Sertifikasi sesudah penuh harus SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY', $e->getMessage());
        }
        $this->assertSame(1, Payable::query()->count());
    }

    public function test_certification_guards_period_closed_and_over_certification(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedSubcontractorPo($company, $branch, $project, $unit, $actor, $subcontractor, '20.0000');
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $this->openPeriod($company, $branch, $project, 2026, 4, ProjectPeriod::STATUS_CLOSED);

        // Tanggal sertifikasi pada periode Closed -> PERIOD_CLOSED sebelum tulis.
        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '5.0000', '2026-04-05', $actor);
            $this->fail('Sertifikasi pada periode Closed harus PERIOD_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }
        $this->assertSame('0.0000', (string) $line->fresh()->certified_quantity);
        $this->assertSame(0, Payable::query()->count());

        // Sertifikasi parsial 12 berhasil; PO tetap Issued.
        $first = app(PayableService::class)->recordSubcontractorCertification(
            $line->id, '12.0000', '2026-03-20', $actor);
        $this->assertSame('6000000.00', $first->computedAmount());
        $this->assertSame('Issued', $po->fresh()->status);

        // +9 melampaui sisa 8 -> ditolak, certified_quantity tidak berubah.
        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '9.0000', '2026-03-21', $actor);
            $this->fail('Sertifikasi berlebih harus SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_CERTIFIED_EXCEEDS_ORDERED_QUANTITY', $e->getMessage());
        }
        $this->assertSame('12.0000', (string) $line->fresh()->certified_quantity);
        $this->assertSame(1, Payable::query()->count());

        // Tepat 8 berhasil dan PO Completed.
        $second = app(PayableService::class)->recordSubcontractorCertification(
            $line->id, '8.0000', '2026-03-22', $actor);
        $this->assertSame('4000000.00', $second->computedAmount());
        $this->assertSame('Completed', $po->fresh()->status);
        $this->assertSame(['IDR' => '10000000.00'],
            app(PayableService::class)->outstandingByCurrency($project->id));
    }

    public function test_certification_on_material_line_is_rejected(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);

        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '1.0000', '2026-03-20', $actor);
            $this->fail('Sertifikasi pada baris material harus PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE.');
        } catch (DomainException $e) {
            $this->assertSame('PAYABLE_CERTIFICATION_REQUIRES_SUBCONTRACTOR_LINE', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());
        $this->assertSame('0.0000', (string) $line->fresh()->certified_quantity);
    }

    public function test_closed_project_rejects_certification(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedSubcontractorPo($company, $branch, $project, $unit, $actor, $subcontractor, '20.0000');
        $this->openPeriod($company, $branch, $project, 2026, 3);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->save();

        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '1.0000', '2026-03-20', $actor);
            $this->fail('Sertifikasi pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());
        $this->assertSame('0.0000', (string) $line->fresh()->certified_quantity);
    }

    public function test_failed_receipt_rolls_back_payable_with_stock(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $secondMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_active' => true, 'is_critical' => false,
        ]);

        $poService = app(PurchaseOrderService::class);
        $po = $poService->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [
                ['material_id' => $material->id, 'quantity' => '60.0000', 'unit_price' => '150000.00'],
                ['material_id' => $secondMaterial->id, 'quantity' => '10.0000', 'unit_price' => '25000.00'],
            ],
        ], $actor);
        $issued = $poService->issue($po->id, $actor);
        [$lineA, $lineB] = $issued->lines()->get()->all();
        $this->openPeriod($company, $branch, $project, 2026, 3);

        // Penerimaan dua baris: baris pertama sah (40 dari 60), baris
        // kedua over-receipt (11 dari 10) — seluruh confirm gagal.
        $gr = app(GoodsReceiptService::class)->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
            'lines' => [
                ['purchase_order_line_id' => $lineA->id, 'quantity' => '40.0000'],
                ['purchase_order_line_id' => $lineB->id, 'quantity' => '11.0000'],
            ],
        ], $actor);
        app(GoodsReceiptService::class)->attachDeliveryNote(
            $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        try {
            app(GoodsReceiptService::class)->confirm($gr->id, $actor);
            $this->fail('Confirm dengan baris over-receipt harus GOODS_RECEIPT_EXCEEDS_PO_QUANTITY.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_EXCEEDS_PO_QUANTITY', $e->getMessage());
        }

        // Tidak ada Payable/StockMovement dari baris pertama yang tertinggal.
        $this->assertSame(0, Payable::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame('Draft', $gr->fresh()->status);
        $this->assertSame('0.0000', (string) $lineA->fresh()->received_quantity);
        $this->assertSame('0.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
    }

    public function test_issued_subcontractor_po_with_payable_cannot_be_cancelled(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedSubcontractorPo($company, $branch, $project, $unit, $actor, $subcontractor, '20.0000');
        $this->openPeriod($company, $branch, $project, 2026, 3);

        // Sertifikasi parsial: PO tetap Issued tetapi sudah berhutang.
        app(PayableService::class)->recordSubcontractorCertification(
            $line->id, '12.0000', '2026-03-20', $actor);
        $this->assertSame('Issued', $po->fresh()->status);

        try {
            app(PurchaseOrderService::class)->cancel($po->id, $actor);
            $this->fail('Cancel PO subkon berhutang harus PURCHASE_ORDER_NOT_CANCELLABLE.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_NOT_CANCELLABLE', $e->getMessage());
        }
        $this->assertSame('Issued', $po->fresh()->status);

        // PO subkon Issued tanpa payable sama sekali -> cancel berhasil.
        [$po2] = $this->issuedSubcontractorPo($company, $branch, $project, $unit, $actor, $subcontractor, '5.0000');
        $cancelled = app(PurchaseOrderService::class)->cancel($po2->id, $actor);
        $this->assertSame('Cancelled', $cancelled->status);
    }

    public function test_certification_validation_and_status_guards(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedSubcontractorPo($company, $branch, $project, $unit, $actor, $subcontractor, '20.0000');
        $this->openPeriod($company, $branch, $project, 2026, 3);

        // Kuantitas nol -> ValidationException field quantity.
        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '0.0000', '2026-03-20', $actor);
            $this->fail('Kuantitas nol harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        // Tanggal tidak ketat -> ValidationException field certification_date.
        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '1.0000', '20/03/2026', $actor);
            $this->fail('Tanggal longgar harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('certification_date', $e->errors());
        }
        $this->assertSame(0, Payable::query()->count());

        // Baris PO subkon Draft -> PURCHASE_ORDER_NOT_ISSUED.
        $draft = app(PurchaseOrderService::class)->createSubcontractorDraft([
            'project_id' => $project->id, 'subcontractor_id' => $subcontractor->id,
            'order_date' => '2026-03-06',
            'lines' => [['rab_item_id' => (int) $line->rab_item_id, 'quantity' => '5.0000', 'unit_price' => '500000.00']],
        ], $actor);
        $draftLine = $draft->lines()->sole();
        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $draftLine->id, '1.0000', '2026-03-20', $actor);
            $this->fail('Sertifikasi pada PO Draft harus PURCHASE_ORDER_NOT_ISSUED.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_NOT_ISSUED', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());
    }

    public function test_outstanding_rejects_both_party_filters(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);

        try {
            app(PayableService::class)->outstandingByCurrency(
                $project->id, supplierId: $supplier->id, subcontractorId: $subcontractor->id);
            $this->fail('Dua filter pihak sekaligus harus InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    /**
     * @return array{Company, Branch, Project, Unit, Material, Supplier, User, Subcontractor}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'status' => Project::STATUS_ACTIVE,
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $material = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_active' => true, 'is_critical' => false,
        ]);
        $supplier = Supplier::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $subcontractor = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $material, $supplier, $actor, $subcontractor];
    }

    /**
     * PO material Issued satu baris 60.0000 @ '150000.00' lewat service.
     *
     * @return array{PurchaseOrder, PurchaseOrderLine}
     */
    private function issuedPo(Project $project, Material $material, Supplier $supplier, User $actor): array
    {
        $poService = app(PurchaseOrderService::class);
        $po = $poService->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [['material_id' => $material->id, 'quantity' => '60.0000', 'unit_price' => '150000.00']],
        ], $actor);
        $issued = $poService->issue($po->id, $actor);

        return [$issued, $issued->lines()->sole()];
    }

    /**
     * PO subkon Issued satu baris `$quantity` @ '500000.00' lewat service.
     *
     * @return array{PurchaseOrder, PurchaseOrderLine}
     */
    private function issuedSubcontractorPo(
        Company $company,
        Branch $branch,
        Project $project,
        Unit $unit,
        User $actor,
        Subcontractor $subcontractor,
        string $quantity,
    ): array {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $rabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'unit_id' => $unit->id, 'volume' => '100.0000', 'unit_price' => '500000.00',
        ]);

        $poService = app(PurchaseOrderService::class);
        $po = $poService->createSubcontractorDraft([
            'project_id' => $project->id, 'subcontractor_id' => $subcontractor->id,
            'order_date' => '2026-03-06',
            'lines' => [['rab_item_id' => $rabItem->id, 'quantity' => $quantity, 'unit_price' => '500000.00']],
        ], $actor);
        $issued = $poService->issue($po->id, $actor);

        return [$issued, $issued->lines()->sole()];
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, int $year, int $month, string $status = ProjectPeriod::STATUS_OPEN): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'year' => $year, 'month' => $month, 'status' => $status,
        ]);
    }
}
