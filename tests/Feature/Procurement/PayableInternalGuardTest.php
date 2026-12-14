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
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Services\PayableService;
use App\Domains\Procurement\Services\PurchaseOrderService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayableInternalGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_record_for_goods_receipt_line_rejects_unconfirmed_receipt_directly(): void
    {
        // Review butir e: GoodsReceipt Draft + barisnya dipanggil
        // langsung ke recordForGoodsReceiptLine (bukan via confirm)
        // -> PAYABLE_GOODS_RECEIPT_NOT_CONFIRMED, nol Payable.
        // Aktor company lain -> AuthorizationException.
        // Pelanggan confirm normal tetap hijau lewat suite existing.
        [, , , $actor, , $grLine] = $this->receiptScenario([
            'goods_receipt_status' => GoodsReceipt::STATUS_DRAFT,
        ]);

        try {
            app(PayableService::class)->recordForGoodsReceiptLine($grLine, $actor);
            $this->fail('Penerimaan Draft harus PAYABLE_GOODS_RECEIPT_NOT_CONFIRMED.');
        } catch (DomainException $e) {
            $this->assertSame('PAYABLE_GOODS_RECEIPT_NOT_CONFIRMED', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());

        // Aktor company lain pada penerimaan Confirmed yang sah
        // tetap ditolak scope strict (guard pertama).
        [, , , , , $confirmedLine] = $this->receiptScenario();
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreignActor = User::factory()->create(['company_id' => $foreignCompany->id]);

        try {
            app(PayableService::class)->recordForGoodsReceiptLine($confirmedLine, $foreignActor);
            $this->fail('Aktor company lain harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(0, Payable::query()->count());
    }

    public function test_record_for_goods_receipt_line_rejects_closed_project_and_subcontractor_po(): void
    {
        // Dua penolakan butir e lain dengan nol tulisan: proyek
        // Closed -> PROJECT_CLOSED; PO subcontractor ->
        // PAYABLE_REQUIRES_MATERIAL_PURCHASE_ORDER.
        [$company, $branch, $project, $actor, , $grLine] = $this->receiptScenario();
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        try {
            app(PayableService::class)->recordForGoodsReceiptLine($grLine, $actor);
            $this->fail('Proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());

        [, , , $actorKedua, , $grLineSubkon] = $this->receiptScenario([
            'purchase_order_type' => PurchaseOrder::TYPE_SUBCONTRACTOR,
        ]);

        try {
            app(PayableService::class)->recordForGoodsReceiptLine($grLineSubkon, $actorKedua);
            $this->fail('PO subcontractor harus PAYABLE_REQUIRES_MATERIAL_PURCHASE_ORDER.');
        } catch (DomainException $e) {
            $this->assertSame('PAYABLE_REQUIRES_MATERIAL_PURCHASE_ORDER', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());
    }

    public function test_record_for_goods_receipt_line_rejects_draft_po_zero_quantity_and_foreign_line(): void
    {
        // Guard status PO, qty backstop, dan kepemilikan baris:
        // masing-masing terisolasi terhadap fixture yang selainnya sah.
        [, , , $actor, , $grLineDraftPo] = $this->receiptScenario([
            'purchase_order_status' => PurchaseOrder::STATUS_DRAFT,
        ]);

        try {
            app(PayableService::class)->recordForGoodsReceiptLine($grLineDraftPo, $actor);
            $this->fail('PO Draft harus PURCHASE_ORDER_NOT_ISSUED.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_NOT_ISSUED', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());

        [, , , $actorKedua, , $grLineNol] = $this->receiptScenario(['quantity' => '0.0000']);

        try {
            app(PayableService::class)->recordForGoodsReceiptLine($grLineNol, $actorKedua);
            $this->fail('Qty baris nol harus PAYABLE_QUANTITY_INVALID.');
        } catch (DomainException $e) {
            $this->assertSame('PAYABLE_QUANTITY_INVALID', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());

        // Baris penerimaan yang baris PO-nya milik PO lain daripada
        // PO header penerimaannya -> GOODS_RECEIPT_LINE_OUT_OF_SCOPE.
        [$company, $branch, $project, $actorKetiga, $purchaseOrder, $grLineAsing] = $this->receiptScenario();
        $foreignLine = PurchaseOrderLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'purchase_order_id' => PurchaseOrder::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'type' => PurchaseOrder::TYPE_MATERIAL,
                'status' => PurchaseOrder::STATUS_ISSUED,
            ])->id,
            'quantity' => '10.0000', 'unit_price' => '1000.00',
            'received_quantity' => '0.0000', 'certified_quantity' => '0.0000',
        ]);
        $grLineAsing->forceFill(['purchase_order_line_id' => $foreignLine->id])->saveQuietly();

        try {
            app(PayableService::class)->recordForGoodsReceiptLine($grLineAsing, $actorKetiga);
            $this->fail('Baris PO lintas header penerimaan harus GOODS_RECEIPT_LINE_OUT_OF_SCOPE.');
        } catch (DomainException $e) {
            $this->assertSame('GOODS_RECEIPT_LINE_OUT_OF_SCOPE', $e->getMessage());
        }
        $this->assertSame(0, Payable::query()->count());
    }

    public function test_subcontractor_certification_rechecks_period_inside_transaction(): void
    {
        // Pin struktural: di recordSubcontractorCertification,
        // panggilan ensureOpen kedua muncul sesudah
        // lockPurchaseOrder (di dalam transaksi terkunci, sebelum
        // penjumlahan kumulatif apa pun).
        $source = file_get_contents(base_path('app/Domains/Procurement/Services/PayableService.php'));
        $this->assertIsString($source);

        $from = strpos($source, 'public function recordSubcontractorCertification(');
        $this->assertNotFalse($from);
        $to = strpos($source, 'public function outstandingByCurrency(', $from);
        $this->assertNotFalse($to);
        $segment = substr($source, $from, $to - $from);

        $firstEnsurePos = strpos($segment, '->ensureOpen(');
        $this->assertNotFalse($firstEnsurePos, 'Fail-fast ensureOpen sebelum transaksi wajib tetap ada.');
        $secondEnsurePos = strpos($segment, '->ensureOpen(', $firstEnsurePos + 1);
        $this->assertNotFalse(
            $secondEnsurePos,
            'ensureOpen kedua wajib ada di dalam transaksi sesudah kunci PO.',
        );

        $lockPos = strpos($segment, '$this->lockPurchaseOrder(');
        $cumulativePos = strpos($segment, '$cumulative = bcadd');
        $this->assertNotFalse($lockPos);
        $this->assertNotFalse($cumulativePos);
        $this->assertLessThan($lockPos, $firstEnsurePos, 'ensureOpen pertama (fail-fast) wajib sebelum kunci PO.');
        $this->assertLessThan($secondEnsurePos, $lockPos, 'ensureOpen kedua wajib sesudah lockPurchaseOrder.');
        $this->assertLessThan($cumulativePos, $secondEnsurePos, 'ensureOpen kedua wajib sebelum penjumlahan kumulatif.');
    }

    public function test_subcontractor_certification_in_closed_period_writes_nothing(): void
    {
        // Periode Closed -> PERIOD_CLOSED, certified_quantity dan
        // Payable tidak berubah (fail-fast pra-transaksi existing).
        [, , , $actor, , $line] = $this->subcontractorScenario();
        $this->assertSame('0.0000', (string) $line->fresh()->certified_quantity);

        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '5.0000', '2026-04-05', $actor);
            $this->fail('Sertifikasi pada periode Closed harus PERIOD_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }

        $this->assertSame('0.0000', (string) $line->fresh()->certified_quantity);
        $this->assertSame(0, Payable::query()->count());
    }

    public function test_subcontractor_certification_rejects_when_period_closes_after_fast_fail(): void
    {
        // Simulasi jendela pra-tx secara sekuensial (tanpa klaim
        // race dua-koneksi di sqlite): ensureOpen pertama lolos,
        // panggilan kedua — yang hanya ada di dalam transaksi
        // terkunci sesudah kunci PO — menolak PERIOD_CLOSED.
        // certified_quantity dan Payable tidak berubah.
        [$company, $branch, $project, $actor, $po, $line] = $this->subcontractorScenario(closed: false);
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);

        $ensureCalls = 0;
        $this->mock(PeriodLockService::class, function ($mock) use (&$ensureCalls, $period): void {
            $mock->shouldReceive('ensureOpen')
                ->twice()
                ->andReturnUsing(function () use (&$ensureCalls, $period): ProjectPeriod {
                    $ensureCalls++;

                    if ($ensureCalls === 1) {
                        return $period;
                    }

                    throw new DomainException('PERIOD_CLOSED');
                });
        });

        try {
            app(PayableService::class)->recordSubcontractorCertification(
                $line->id, '5.0000', '2026-03-20', $actor);
            $this->fail('Periode yang tertutup sesudah fail-fast harus PERIOD_CLOSED di dalam transaksi.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }

        $this->assertSame(2, $ensureCalls);
        $this->assertSame('0.0000', (string) $line->fresh()->certified_quantity);
        $this->assertSame(0, Payable::query()->count());
        $this->assertSame(PurchaseOrder::STATUS_ISSUED, $po->fresh()->status);
    }

    /**
     * Skenario penerimaan langsung via factory (tanpa confirm):
     * mengembalikan aktor + baris penerimaan untuk dipanggil
     * langsung ke recordForGoodsReceiptLine.
     *
     * @param  array{purchase_order_type?: string, purchase_order_status?: string, goods_receipt_status?: string, quantity?: string}  $overrides
     * @return array{Company, Branch, Project, User, PurchaseOrder, GoodsReceiptLine}
     */
    private int $receiptScenarioSeq = 0;

    private function receiptScenario(array $overrides = []): array
    {
        // Kode unik per panggilan: satu test memanggil skenario
        // penerimaan beberapa kali berurutan.
        $seq = ++$this->receiptScenarioSeq;
        $company = Company::factory()->create(['code' => 'K'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT)]);
        $branch = Branch::factory()->create([
            'company_id' => $company->id,
            'code' => 'B'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT),
        ]);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT),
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
        $actor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $this->useCompanyContext($actor);

        $isSubcontractor = ($overrides['purchase_order_type'] ?? PurchaseOrder::TYPE_MATERIAL)
            === PurchaseOrder::TYPE_SUBCONTRACTOR;

        $purchaseOrder = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id,
            'type' => $overrides['purchase_order_type'] ?? PurchaseOrder::TYPE_MATERIAL,
            'status' => $overrides['purchase_order_status'] ?? PurchaseOrder::STATUS_ISSUED,
            'supplier_id' => $isSubcontractor ? null : $supplier->id,
            'subcontractor_id' => $isSubcontractor ? $subcontractor->id : null,
            'order_date' => '2026-03-06',
        ]);
        $poLine = PurchaseOrderLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'purchase_order_id' => $purchaseOrder->id,
            'material_id' => $material->id, 'unit_id' => $unit->id,
            'quantity' => '60.0000', 'unit_price' => '150000.00',
            'received_quantity' => '0.0000', 'certified_quantity' => '0.0000',
        ]);
        $goodsReceipt = GoodsReceipt::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'purchase_order_id' => $purchaseOrder->id,
            'status' => $overrides['goods_receipt_status'] ?? GoodsReceipt::STATUS_CONFIRMED,
            'received_date' => '2026-03-10',
        ]);
        $grLine = GoodsReceiptLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'goods_receipt_id' => $goodsReceipt->id,
            'purchase_order_line_id' => $poLine->id,
            'quantity' => $overrides['quantity'] ?? '5.0000',
        ]);

        return [$company, $branch, $project, $actor, $purchaseOrder, $grLine];
    }

    /**
     * PO subkon Issued satu baris 20.0000 lewat service pemiliknya.
     * Bila $closed, periode sertifikasi April dibuat Closed;
     * bila tidak, tanpa periode sama sekali (mock yang mengisi
     * ensureOpen pada skenario jendela).
     *
     * @return array{Company, Branch, Project, User, PurchaseOrder, PurchaseOrderLine}
     */
    private function subcontractorScenario(bool $closed = true): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'status' => Project::STATUS_ACTIVE,
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $subcontractor = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $this->useCompanyContext($actor);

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
            'lines' => [['rab_item_id' => $rabItem->id, 'quantity' => '20.0000', 'unit_price' => '500000.00']],
        ], $actor);
        $issued = $poService->issue($po->id, $actor);

        if ($closed) {
            ProjectPeriod::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'year' => 2026, 'month' => 4,
                'status' => ProjectPeriod::STATUS_CLOSED,
            ]);
        }

        return [$company, $branch, $project, $actor, $issued, $issued->lines()->sole()];
    }
}
