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
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Filament\Resources\Pages\CreateGoodsReceipt;
use App\Domains\Procurement\Filament\Resources\Pages\EditGoodsReceipt;
use App\Domains\Procurement\Filament\Resources\Pages\ViewGoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Services\GoodsReceiptService;
use App\Domains\Procurement\Services\PurchaseOrderService;
use App\Domains\Procurement\Services\StockService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class GoodsReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_partial_receipt_moves_stock_numbers_and_advances_po(): void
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
        $this->assertNull($gr->number);
        $this->assertSame('Draft', $gr->status);
        $this->assertSame('0.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));

        // Confirm tanpa surat jalan: DELIVERY_NOTE_REQUIRED, nomor belum lahir.
        try {
            app(GoodsReceiptService::class)->confirm($gr->id, $actor);
            $this->fail('Confirm tanpa surat jalan harus DELIVERY_NOTE_REQUIRED.');
        } catch (DomainException $e) {
            $this->assertSame('DELIVERY_NOTE_REQUIRED', $e->getMessage());
        }
        $this->assertSame(0, $this->goodsReceiptRegistryCount());
        $this->assertSame('Draft', $gr->fresh()->status);

        $note = app(GoodsReceiptService::class)->attachDeliveryNote(
            $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);
        $this->assertSame('delivery_note', $note->type);
        $this->assertSame(GoodsReceipt::class, $note->attachable_type);
        $this->assertSame((int) $gr->id, (int) $note->attachable_id);
        $this->assertSame('Submitted', $note->status);

        $confirmed = app(GoodsReceiptService::class)->confirm($gr->id, $actor);

        $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000001', $confirmed->number);
        $this->assertSame('Confirmed', $confirmed->status);
        $this->assertSame((int) $actor->id, (int) $confirmed->confirmed_by);
        $this->assertNotNull($confirmed->confirmed_at);
        $this->assertSame('40.0000', $line->fresh()->received_quantity);
        $this->assertSame('40.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('150000.0000', app(StockService::class)->averageCost($project->id, $material->id, 'IDR'));
        $this->assertSame('Issued', $po->fresh()->status); // parsial: belum Completed

        $grLine = $confirmed->lines()->sole();
        $movement = StockMovement::query()->sole();
        $this->assertSame(StockMovement::TYPE_IN, $movement->type);
        $this->assertSame((int) $grLine->id, (int) $movement->goods_receipt_line_id);
        $this->assertSame((int) $line->id, (int) $movement->purchase_order_line_id);
        $this->assertSame(GoodsReceipt::class, $movement->source_type);
        $this->assertSame((int) $confirmed->id, (int) $movement->source_id);
        $this->assertSame('150000.0000', (string) $movement->unit_cost);

        // Satu audit receipt per confirm; movement IN punya audit service existing.
        $this->assertSame(1, $this->goodsReceiptAuditCount($confirmed->id, 'confirmed'));
        $this->assertSame(0, $this->goodsReceiptAuditCount($confirmed->id, 'updated'));
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', StockMovement::class)
            ->where('auditable_id', $movement->id)
            ->where('event', 'created')
            ->count());

        // Confirm kedua dan attach sesudah Confirmed ditolak NOT_DRAFT.
        try {
            app(GoodsReceiptService::class)->confirm($gr->id, $actor);
            $this->fail('Confirm kedua harus GOODS_RECEIPT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_NOT_DRAFT', $e->getMessage());
        }

        try {
            app(GoodsReceiptService::class)->attachDeliveryNote(
                $gr->id, UploadedFile::fake()->create('surat-jalan-2.pdf', 80, 'application/pdf'), $actor);
            $this->fail('Attach pada penerimaan Confirmed harus GOODS_RECEIPT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_NOT_DRAFT', $e->getMessage());
        }
    }

    public function test_confirm_exceeding_po_quantity_is_rejected_before_number_and_stock(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(GoodsReceiptService::class);

        $first = $this->confirmedReceipt($service, $po, $line, '40.0000', $actor);
        $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000001', $first->number);

        // Penerimaan kedua 30.0000 (kumulatif 70 > 60) dengan surat jalan
        // terpasang -> GOODS_RECEIPT_EXCEEDS_PO_QUANTITY; registry tetap 1
        // nomor, onHand tetap 40.0000, received_quantity tetap 40.0000.
        $second = $service->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-11',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '30.0000']],
        ], $actor);
        $service->attachDeliveryNote(
            $second->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        try {
            $service->confirm($second->id, $actor);
            $this->fail('Kumulatif penerimaan melebihi qty PO harus GOODS_RECEIPT_EXCEEDS_PO_QUANTITY.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_EXCEEDS_PO_QUANTITY', $e->getMessage());
        }

        $this->assertSame(1, $this->goodsReceiptRegistryCount());
        $this->assertSame('40.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('40.0000', $line->fresh()->received_quantity);
        $this->assertSame('Draft', $second->fresh()->status);
        $this->assertNull($second->fresh()->number);
        $this->assertSame(1, StockMovement::query()->count());

        // Penerimaan ketiga tepat 20.0000 berhasil dan PO menjadi Completed.
        $third = $this->confirmedReceipt($service, $po, $line, '20.0000', $actor);
        $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000002', $third->number);
        $this->assertSame('60.0000', $line->fresh()->received_quantity);
        $this->assertSame('Completed', $po->fresh()->status);
        $this->assertSame('60.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', PurchaseOrder::class)
            ->where('auditable_id', $po->id)
            ->where('event', 'completed')
            ->count());
    }

    public function test_confirm_in_closed_or_undefined_period_is_rejected_before_number_and_stock(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        $service = app(GoodsReceiptService::class);

        // Periode bulan received_date berstatus Closed -> PERIOD_CLOSED.
        $this->openPeriod($company, $branch, $project, 2026, 4, ProjectPeriod::STATUS_CLOSED);
        $closedPeriodReceipt = $service->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-04-10',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '10.0000']],
        ], $actor);
        $service->attachDeliveryNote(
            $closedPeriodReceipt->id,
            UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        try {
            $service->confirm($closedPeriodReceipt->id, $actor);
            $this->fail('Confirm pada periode Closed harus PERIOD_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }

        // Bulan tanpa baris periode sama sekali -> PERIOD_NOT_DEFINED.
        $undefinedReceipt = $service->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-05-10',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '10.0000']],
        ], $actor);
        $service->attachDeliveryNote(
            $undefinedReceipt->id,
            UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        try {
            $service->confirm($undefinedReceipt->id, $actor);
            $this->fail('Confirm pada bulan tanpa periode harus PERIOD_NOT_DEFINED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_NOT_DEFINED', $e->getMessage());
        }

        // Keduanya: tidak ada nomor GOODS_RECEIPT baru, tidak ada StockMovement baru.
        $this->assertSame(0, $this->goodsReceiptRegistryCount());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame('Draft', $closedPeriodReceipt->fresh()->status);
        $this->assertSame('Draft', $undefinedReceipt->fresh()->status);
        $this->assertSame('0.0000', $line->fresh()->received_quantity);
    }

    public function test_receipt_against_draft_or_subcontractor_po_cannot_confirm(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $poService = app(PurchaseOrderService::class);
        $service = app(GoodsReceiptService::class);

        // PO Draft material: createDraft penerimaan boleh (disiapkan
        // mendahului terbit), confirm menolak PURCHASE_ORDER_NOT_ISSUED.
        $draftPo = $poService->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [['material_id' => $material->id, 'quantity' => '60.0000', 'unit_price' => '150000.00']],
        ], $actor);
        $draftLine = $draftPo->lines()->sole();

        $gr = $service->createDraft([
            'purchase_order_id' => $draftPo->id, 'received_date' => '2026-03-10',
            'lines' => [['purchase_order_line_id' => $draftLine->id, 'quantity' => '10.0000']],
        ], $actor);
        $this->assertSame('Draft', $gr->status);
        $service->attachDeliveryNote(
            $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        try {
            $service->confirm($gr->id, $actor);
            $this->fail('Confirm terhadap PO Draft harus PURCHASE_ORDER_NOT_ISSUED.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_NOT_ISSUED', $e->getMessage());
        }

        // PO subkon ditolak pada create dengan GOODS_RECEIPT_REQUIRES_MATERIAL_PO.
        [$subPo, $subLine] = $this->issuedSubcontractorPo($company, $branch, $project, $unit, $actor);

        try {
            $service->createDraft([
                'purchase_order_id' => $subPo->id, 'received_date' => '2026-03-10',
                'lines' => [['purchase_order_line_id' => $subLine->id, 'quantity' => '1.0000']],
            ], $actor);
            $this->fail('Penerimaan terhadap PO subkon harus GOODS_RECEIPT_REQUIRES_MATERIAL_PO.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_REQUIRES_MATERIAL_PO', $e->getMessage());
        }

        // Confirm juga menolak PO subkon (hanya dapat muncul lewat data
        // termanipulasi di luar service, karena createDraft menolaknya):
        // penerimaan barang bukan jalur subkon — sertifikasi Task 9-lah jalurnya.
        $subReceipt = GoodsReceipt::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'purchase_order_id' => $subPo->id,
            'received_date' => '2026-03-10',
        ]);
        GoodsReceiptLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'goods_receipt_id' => $subReceipt->id,
            'purchase_order_line_id' => $subLine->id,
            'quantity' => '1.0000',
        ]);
        $service->attachDeliveryNote(
            $subReceipt->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        try {
            $service->confirm($subReceipt->id, $actor);
            $this->fail('Confirm penerimaan terhadap PO subkon harus GOODS_RECEIPT_REQUIRES_MATERIAL_PO.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_REQUIRES_MATERIAL_PO', $e->getMessage());
        }

        $this->assertSame(0, $this->goodsReceiptRegistryCount());
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_closed_project_rejects_create_attach_and_confirm(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(GoodsReceiptService::class);

        $gr = $service->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '10.0000']],
        ], $actor);

        $project->update(['status' => Project::STATUS_CLOSED]);

        // Create pada proyek Closed ditolak sebelum tulis apa pun.
        try {
            $service->createDraft([
                'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
                'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '5.0000']],
            ], $actor);
            $this->fail('Create penerimaan pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(1, GoodsReceipt::query()->count());

        // Attach ditolak sebelum storeFile: tidak ada objek di disk s3.
        try {
            $service->attachDeliveryNote(
                $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);
            $this->fail('Attach pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame([], Storage::disk('s3')->allFiles());

        // Confirm juga ditolak Closed sebelum nomor/movement.
        try {
            $service->confirm($gr->id, $actor);
            $this->fail('Confirm pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, $this->goodsReceiptRegistryCount());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame('Draft', $gr->fresh()->status);
    }

    public function test_issued_po_cancel_rule_completed_with_receipts(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $poService = app(PurchaseOrderService::class);

        // PO Issued tanpa penerimaan kini dapat di-cancel (staging Task 4 selesai).
        [$issuedWithoutReceipt] = $this->issuedPo($project, $material, $supplier, $actor);
        $cancelled = $poService->cancel($issuedWithoutReceipt->id, $actor);
        $this->assertSame('Cancelled', $cancelled->status);

        // Sesudah ada GoodsReceipt Draft yang merujuknya -> tidak dapat di-cancel.
        [$issuedWithReceipt, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        app(GoodsReceiptService::class)->createDraft([
            'purchase_order_id' => $issuedWithReceipt->id, 'received_date' => '2026-03-10',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '10.0000']],
        ], $actor);

        try {
            $poService->cancel($issuedWithReceipt->id, $actor);
            $this->fail('Cancel PO Issued yang sudah punya penerimaan harus PURCHASE_ORDER_NOT_CANCELLABLE.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_NOT_CANCELLABLE', $e->getMessage());
        }
        $this->assertSame('Issued', $issuedWithReceipt->fresh()->status);

        // Draft cancel tetap pola Task 4: berhasil dari Draft.
        $draft = $poService->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [['material_id' => $material->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
        ], $actor);
        $this->assertSame('Cancelled', $poService->cancel($draft->id, $actor)->status);

        // Ruling Task 8: PO Draft yang sudah dirujuk GoodsReceipt Draft
        // juga tidak dapat di-cancel (exception sama dengan cabang
        // Issued) — mencegah GR yatim yang tak pernah bisa confirm.
        $draftWithReceipt = $poService->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [['material_id' => $material->id, 'quantity' => '5.0000', 'unit_price' => '1000.00']],
        ], $actor);
        app(GoodsReceiptService::class)->createDraft([
            'purchase_order_id' => $draftWithReceipt->id, 'received_date' => '2026-03-10',
            'lines' => [['purchase_order_line_id' => $draftWithReceipt->lines()->first()->id, 'quantity' => '1.0000']],
        ], $actor);

        try {
            $poService->cancel($draftWithReceipt->id, $actor);
            $this->fail('Cancel PO Draft yang sudah punya penerimaan harus PURCHASE_ORDER_NOT_CANCELLABLE.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_NOT_CANCELLABLE', $e->getMessage());
        }
        $this->assertSame('Draft', $draftWithReceipt->fresh()->status);
    }

    public function test_create_draft_validates_lines_date_quantity_and_scope_strictly(): void
    {
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        [, $otherLine] = $this->issuedPo($project, $material, $supplier, $actor);
        $service = app(GoodsReceiptService::class);

        // Tanpa baris -> GOODS_RECEIPT_NO_LINES.
        try {
            $service->createDraft([
                'purchase_order_id' => $po->id, 'received_date' => '2026-03-10', 'lines' => [],
            ], $actor);
            $this->fail('Penerimaan tanpa baris harus GOODS_RECEIPT_NO_LINES.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_NO_LINES', $e->getMessage());
        }

        // Baris PO lain -> GOODS_RECEIPT_LINE_OUT_OF_SCOPE.
        try {
            $service->createDraft([
                'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
                'lines' => [['purchase_order_line_id' => $otherLine->id, 'quantity' => '1.0000']],
            ], $actor);
            $this->fail('Baris PO lain harus GOODS_RECEIPT_LINE_OUT_OF_SCOPE.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_LINE_OUT_OF_SCOPE', $e->getMessage());
        }

        // Baris duplikat dalam payload -> kode yang sama.
        try {
            $service->createDraft([
                'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
                'lines' => [
                    ['purchase_order_line_id' => $line->id, 'quantity' => '1.0000'],
                    ['purchase_order_line_id' => $line->id, 'quantity' => '2.0000'],
                ],
            ], $actor);
            $this->fail('Baris duplikat harus GOODS_RECEIPT_LINE_OUT_OF_SCOPE.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_LINE_OUT_OF_SCOPE', $e->getMessage());
        }

        // received_date tidak ketat Y-m-d -> ValidationException field received_date.
        try {
            $service->createDraft([
                'purchase_order_id' => $po->id, 'received_date' => '10/03/2026',
                'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '1.0000']],
            ], $actor);
            $this->fail('received_date tidak ketat harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('received_date', $e->errors());
        }

        // Quantity nol dan eksponen ditolak pada field barisnya.
        foreach (['0.0000', '1e3'] as $badQuantity) {
            try {
                $service->createDraft([
                    'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
                    'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => $badQuantity]],
                ], $actor);
                $this->fail("Quantity '{$badQuantity}' harus ValidationException lines.0.quantity.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('lines.0.quantity', $e->errors());
            }
        }

        // Aktor cabang lain -> AuthorizationException (scope strict).
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $outsideActor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $otherBranch->id,
        ]);
        try {
            $service->createDraft([
                'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
                'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '1.0000']],
            ], $outsideActor);
            $this->fail('Aktor cabang lain harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Seluruh penolakan tidak menulis penerimaan.
        $this->assertSame(0, GoodsReceipt::query()->count());
    }

    public function test_replace_lines_only_on_draft_and_does_not_move_stock(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(GoodsReceiptService::class);

        $gr = $service->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => '40.0000']],
        ], $actor);

        $replaced = $service->replaceLines($gr->id, [
            ['purchase_order_line_id' => $line->id, 'quantity' => '25.0000'],
        ], $actor);
        $this->assertSame('25.0000', (string) $replaced->lines()->sole()->quantity);
        $this->assertSame('0.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('0.0000', $line->fresh()->received_quantity);

        $service->attachDeliveryNote(
            $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);
        $service->confirm($gr->id, $actor);
        $this->assertSame('25.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));

        try {
            $service->replaceLines($gr->id, [
                ['purchase_order_line_id' => $line->id, 'quantity' => '1.0000'],
            ], $actor);
            $this->fail('replaceLines pada penerimaan Confirmed harus GOODS_RECEIPT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_NOT_DRAFT', $e->getMessage());
        }
        $this->assertSame('25.0000', (string) $gr->fresh()->lines()->sole()->quantity);
    }

    public function test_confirm_multi_line_receipt_moves_each_line_and_completes_only_when_all_full(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $secondMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_active' => true, 'is_critical' => false,
        ]);

        $poService = app(PurchaseOrderService::class);
        $po = $poService->issue($poService->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [
                ['material_id' => $material->id, 'quantity' => '10.0000', 'unit_price' => '1000.00'],
                ['material_id' => $secondMaterial->id, 'quantity' => '5.0000', 'unit_price' => '2000.00'],
            ],
        ], $actor)->id, $actor);
        [$lineA, $lineB] = $po->lines()->get()->all();
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(GoodsReceiptService::class);
        $stock = app(StockService::class);

        // Satu penerimaan dua baris: A penuh (10/10), B parsial (3/5).
        $gr = $service->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
            'lines' => [
                ['purchase_order_line_id' => $lineA->id, 'quantity' => '10.0000'],
                ['purchase_order_line_id' => $lineB->id, 'quantity' => '3.0000'],
            ],
        ], $actor);
        $service->attachDeliveryNote(
            $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);
        $service->confirm($gr->id, $actor);

        $this->assertSame('10.0000', $lineA->fresh()->received_quantity);
        $this->assertSame('3.0000', $lineB->fresh()->received_quantity);
        $this->assertSame('10.0000', $stock->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('3.0000', $stock->onHandQuantity($project->id, $secondMaterial->id, 'IDR'));
        $this->assertSame(2, StockMovement::query()->where('type', StockMovement::TYPE_IN)->count());
        $this->assertSame('Issued', $po->fresh()->status);

        // Sisa B 2.0000 melengkapi PO: menjadi Completed.
        $this->confirmedReceipt($service, $po, $lineB, '2.0000', $actor);
        $this->assertSame('5.0000', $lineB->fresh()->received_quantity);
        $this->assertSame('Completed', $po->fresh()->status);
    }

    public function test_filament_create_goods_receipt_and_confirm_action_from_view(): void
    {
        Storage::fake('s3');
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->scenario();
        $actor->givePermissionTo([
            'procurement.goods-receipts.view',
            'procurement.goods-receipts.create',
            'procurement.goods-receipts.update',
        ]);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);
        [$po, $line] = $this->issuedPo($project, $material, $supplier, $actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);

        $this->get('/admin/goods-receipts/create')->assertOk();

        Livewire::test(CreateGoodsReceipt::class)
            ->fillForm([
                'purchase_order_id' => $po->id,
                'received_date' => '2026-03-10',
                'lines' => [[
                    'purchase_order_line_id' => $line->id,
                    'quantity' => '40.0000',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $gr = GoodsReceipt::query()->sole();
        $this->assertSame('Draft', $gr->status);
        $this->assertNull($gr->number);
        $this->assertDatabaseHas('goods_receipts', [
            'purchase_order_id' => $po->id,
            'project_id' => $project->id,
            'status' => 'Draft',
        ]);

        // Edit Draft lewat replaceLines dari halaman edit UI.
        Livewire::test(EditGoodsReceipt::class, ['record' => $gr->id])
            ->fillForm([
                'lines' => [[
                    'purchase_order_line_id' => $line->id,
                    'quantity' => '30.0000',
                ]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('30.0000', (string) $gr->fresh()->lines()->sole()->quantity);

        Livewire::test(ViewGoodsReceipt::class, ['record' => $gr->id])
            ->assertActionVisible('attach_delivery_note')
            ->callAction('attach_delivery_note', data: [
                'file' => UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'),
            ])
            ->assertActionVisible('confirm')
            ->callAction('confirm');

        $confirmed = $gr->fresh();
        $this->assertSame('Confirmed', $confirmed->status);
        $this->assertSame('KNS-JKT-PRJ001-GOODS_RECEIPT-2026-000001', $confirmed->number);
        $this->assertSame('30.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('Issued', $po->fresh()->status);
        $note = $confirmed->deliveryNotes()->sole();
        $this->assertSame('delivery_note', $note->type);
        $this->assertSame('Submitted', $note->status);
    }

    /**
     * @return array{Company, Branch, Project, Unit, Material, Supplier, User}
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
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $material, $supplier, $actor];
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
     * @return array{PurchaseOrder, PurchaseOrderLine}
     */
    private function issuedSubcontractorPo(Company $company, Branch $branch, Project $project, Unit $unit, User $actor): array
    {
        $subcontractor = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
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
            'lines' => [['rab_item_id' => $rabItem->id, 'quantity' => '5.0000', 'unit_price' => '500000.00']],
        ], $actor);
        $issued = $poService->issue($po->id, $actor);

        return [$issued, $issued->lines()->sole()];
    }

    private function confirmedReceipt(GoodsReceiptService $service, PurchaseOrder $po, PurchaseOrderLine $line, string $quantity, User $actor): GoodsReceipt
    {
        $gr = $service->createDraft([
            'purchase_order_id' => $po->id, 'received_date' => '2026-03-10',
            'lines' => [['purchase_order_line_id' => $line->id, 'quantity' => $quantity]],
        ], $actor);
        $service->attachDeliveryNote(
            $gr->id, UploadedFile::fake()->create('surat-jalan.pdf', 80, 'application/pdf'), $actor);

        return $service->confirm($gr->id, $actor);
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, int $year, int $month, string $status = ProjectPeriod::STATUS_OPEN): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'year' => $year, 'month' => $month, 'status' => $status,
        ]);
    }

    private function goodsReceiptRegistryCount(): int
    {
        return IssuedDocumentNumber::query()
            ->where('document_type', 'GOODS_RECEIPT')
            ->count();
    }

    private function goodsReceiptAuditCount(int $goodsReceiptId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', GoodsReceipt::class)
            ->where('auditable_id', $goodsReceiptId)
            ->where('event', $event)
            ->count();
    }
}
