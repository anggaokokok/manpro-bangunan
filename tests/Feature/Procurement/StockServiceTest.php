<?php

namespace Tests\Feature\Procurement;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Filament\Resources\Pages\CreateStockMovement;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Services\StockService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class StockServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_average_cost_is_receipt_weighted_and_issue_is_valued_at_pre_issue_average(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockService::class);
        $poLine = $this->purchaseOrderLine($company, $branch, $project, $material);

        // Dua penerimaan se-pool lewat recordReceiptIn (pintu yang sama yang
        // dipakai Task 7): 10.0000 @ '100.00' lalu 10.0000 @ '200.00', IDR.
        // Sejak Task 7 FK goods_receipt_line_id aktif (C-3), fixture memakai
        // baris penerimaan nyata dari factory Task 7; maksud assertion
        // tautan receiptnya utuh (id baris penerimaan tersimpan apa adanya).
        $firstLine = $this->receiptLine($company, $branch, $project, $poLine);
        $secondLine = $this->receiptLine($company, $branch, $project, $poLine);
        $first = $service->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            '10.0000', '100.00', 'IDR', '2026-03-05',
            (int) $poLine->id, (int) $firstLine->id, (int) $firstLine->goods_receipt_id, $actor,
        );
        $service->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            '10.0000', '200.00', 'IDR', '2026-03-06',
            (int) $poLine->id, (int) $secondLine->id, (int) $secondLine->goods_receipt_id, $actor,
        );

        $this->assertSame(StockMovement::TYPE_IN, $first->type);
        $this->assertSame('100.0000', (string) $first->unit_cost);
        $this->assertSame('App\Domains\Procurement\Models\GoodsReceipt', $first->source_type);
        $this->assertSame((int) $firstLine->goods_receipt_id, (int) $first->source_id);
        $this->assertSame((int) $poLine->id, (int) $first->purchase_order_line_id);
        $this->assertSame((int) $firstLine->id, (int) $first->goods_receipt_line_id);
        $this->assertNull($first->rab_item_id);
        $this->assertSame((int) $actor->id, (int) $first->created_by);

        // averageCost = (10x100 + 10x200) / 20 = '150.0000'.
        $this->assertSame('20.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('150.0000', $service->averageCost((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('3000.00', $service->stockValue((int) $project->id, (int) $material->id, 'IDR'));

        // issue keluar 15.0000 ke RabItem proyek pada periode Open:
        //   movement.out.unit_cost === '150.0000', computedTotal === '2250.00',
        //   onHandQuantity === '5.0000', stockValue === '750.00'.
        $out = $service->issue($this->issuePayload($project, $material, $rabItem, [
            'quantity' => '15.0000',
            'movement_date' => '2026-03-12',
        ]), $actor);

        $this->assertSame(StockMovement::TYPE_OUT, $out->type);
        $this->assertSame('15.0000', (string) $out->quantity);
        $this->assertSame('150.0000', (string) $out->unit_cost);
        $this->assertSame('2250.00', $out->computedTotal());
        $this->assertNull($out->source_type);
        $this->assertSame((int) $rabItem->id, (int) $out->rab_item_id);
        $this->assertSame('5.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('750.00', $service->stockValue((int) $project->id, (int) $material->id, 'IDR'));

        // Sesudah issue, averageCost tetap '150.0000' (dari penerimaan, §14.1).
        $this->assertSame('150.0000', $service->averageCost((int) $project->id, (int) $material->id, 'IDR'));

        // Satu audit manual stock_issued untuk movement keluar; observer
        // generik ditekan (tidak ada baris created ganda).
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', StockMovement::class)
            ->where('auditable_id', $out->id)
            ->where('event', 'stock_issued')
            ->count());
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', StockMovement::class)
            ->where('auditable_id', $out->id)
            ->count());
    }

    public function test_currency_pools_are_valued_separately(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockService::class);
        $poLine = $this->purchaseOrderLine($company, $branch, $project, $material);

        // Pool IDR terisi 10 @ 100; pool USD terisi 10 @ 10 — averageCost dan
        // onHandQuantity per currency tidak saling menular, dan issue USD
        // menolak bila saldo pool USD tidak cukup walau pool IDR besar.
        $idrLine = $this->receiptLine($company, $branch, $project, $poLine);
        $usdLine = $this->receiptLine($company, $branch, $project, $poLine);
        $service->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            '10.0000', '100.00', 'IDR', '2026-03-05',
            (int) $poLine->id, (int) $idrLine->id, (int) $idrLine->goods_receipt_id, $actor,
        );
        $service->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            '10.0000', '10.00', 'USD', '2026-03-05',
            (int) $poLine->id, (int) $usdLine->id, (int) $usdLine->goods_receipt_id, $actor,
        );

        $this->assertSame('10.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('10.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'USD'));
        $this->assertSame('100.0000', $service->averageCost((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('10.0000', $service->averageCost((int) $project->id, (int) $material->id, 'USD'));
        $this->assertSame('1000.00', $service->stockValue((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('100.00', $service->stockValue((int) $project->id, (int) $material->id, 'USD'));

        // Saldo gabungan 20 tidak menolong pool USD: issue 11 USD ditolak.
        try {
            $service->issue($this->issuePayload($project, $material, $rabItem, [
                'quantity' => '11.0000',
                'currency_code' => 'USD',
                'movement_date' => '2026-03-12',
            ]), $actor);
            $this->fail('Issue USD melebihi saldo pool USD harus STOCK_INSUFFICIENT.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_INSUFFICIENT', $e->getMessage());
        }

        $this->assertSame(0, StockMovement::query()
            ->where('type', StockMovement::TYPE_OUT)
            ->where('currency_code', 'USD')
            ->count());

        // Issue USD yang sah dinilai dari rata-rata pool USD dan tidak
        // menyentuh pool IDR.
        $out = $service->issue($this->issuePayload($project, $material, $rabItem, [
            'quantity' => '4.0000',
            'currency_code' => 'USD',
            'movement_date' => '2026-03-12',
        ]), $actor);

        $this->assertSame('10.0000', (string) $out->unit_cost);
        $this->assertSame('6.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'USD'));
        $this->assertSame('10.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'IDR'));
    }

    public function test_issue_guard_insufficient_closed_strict_date_and_period(): void
    // issue > onHand -> STOCK_INSUFFICIENT tanpa baris baru;
    // movement_date '12/03/2026' -> ValidationException movement_date;
    // periode bulan movement Closed -> PERIOD_CLOSED; bulan tanpa baris
    // periode -> PERIOD_NOT_DEFINED; proyek Closed -> PROJECT_CLOSED;
    // rab_item_id kosong -> ValidationException rab_item_id;
    // aktor cabang lain -> AuthorizationException.
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockService::class);
        $poLine = $this->purchaseOrderLine($company, $branch, $project, $material);

        $receiptLine = $this->receiptLine($company, $branch, $project, $poLine);
        $service->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            '10.0000', '100.00', 'IDR', '2026-03-05',
            (int) $poLine->id, (int) $receiptLine->id, (int) $receiptLine->goods_receipt_id, $actor,
        );

        $payload = fn (array $overrides = []): array => $this->issuePayload($project, $material, $rabItem, array_merge([
            'quantity' => '1.0000',
            'movement_date' => '2026-03-12',
        ], $overrides));

        // Kecukupan: issue 11 > saldo pool 10 ditolak tanpa baris baru.
        try {
            $service->issue($payload(['quantity' => '11.0000']), $actor);
            $this->fail('Issue melebihi saldo harus STOCK_INSUFFICIENT.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_INSUFFICIENT', $e->getMessage());
        }

        // Tanggal tidak ketat Y-m-d -> ValidationException field movement_date.
        try {
            $service->issue($payload(['movement_date' => '12/03/2026']), $actor);
            $this->fail("movement_date '12/03/2026' harus ValidationException field movement_date.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('movement_date', $e->errors());
        }

        // Kuantitas eksponen ditolak sebelum bcmath -> ValidationException quantity.
        try {
            $service->issue($payload(['quantity' => '1e3']), $actor);
            $this->fail("quantity '1e3' harus ValidationException field quantity.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        // rab_item_id kosong -> ValidationException field rab_item_id.
        try {
            $service->issue($payload(['rab_item_id' => null]), $actor);
            $this->fail('rab_item_id kosong harus ValidationException field rab_item_id.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rab_item_id', $e->errors());
        }

        // RabItem proyek lain -> RAB_ITEM_NOT_USABLE.
        $otherRabItem = $this->rabItemForOtherProject($company, $branch, $unit);
        try {
            $service->issue($payload(['rab_item_id' => $otherRabItem->id]), $actor);
            $this->fail('RabItem proyek lain harus RAB_ITEM_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_ITEM_NOT_USABLE', $e->getMessage());
        }

        // Material nonaktif -> MATERIAL_NOT_USABLE.
        $inactiveMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_active' => false, 'is_critical' => false,
        ]);
        try {
            $service->issue($payload(['material_id' => $inactiveMaterial->id]), $actor);
            $this->fail('Material nonaktif harus MATERIAL_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('MATERIAL_NOT_USABLE', $e->getMessage());
        }

        // Periode bulan movement Closed -> PERIOD_CLOSED.
        $this->openPeriod($company, $branch, $project, 2026, 4, ProjectPeriod::STATUS_CLOSED);
        try {
            $service->issue($payload(['movement_date' => '2026-04-10']), $actor);
            $this->fail('Movement pada periode Closed harus PERIOD_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }

        // Bulan tanpa baris periode -> PERIOD_NOT_DEFINED (fail-closed).
        try {
            $service->issue($payload(['movement_date' => '2026-05-10']), $actor);
            $this->fail('Movement pada bulan tanpa periode harus PERIOD_NOT_DEFINED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_NOT_DEFINED', $e->getMessage());
        }

        // Aktor cabang lain -> AuthorizationException (scope strict).
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $outsideActor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $otherBranch->id,
        ]);
        try {
            $service->issue($payload(), $outsideActor);
            $this->fail('Aktor cabang lain harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Proyek Closed -> PROJECT_CLOSED.
        $project->update(['status' => Project::STATUS_CLOSED]);
        try {
            $service->issue($payload(), $actor);
            $this->fail('Issue untuk proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        // Seluruh penolakan di atas tidak menulis movement baru: hanya
        // penerimaan awal yang ada.
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_adjustment_moves_balance_without_changing_receipt_average_and_never_goes_negative(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockService::class);
        $poLine = $this->purchaseOrderLine($company, $branch, $project, $material);

        $receiptLine = $this->receiptLine($company, $branch, $project, $poLine);
        $service->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            '10.0000', '100.00', 'IDR', '2026-03-05',
            (int) $poLine->id, (int) $receiptLine->id, (int) $receiptLine->goods_receipt_id, $actor,
        );

        // Adjustment -3 dinilai dari averageCost pemanggil (100.0000);
        // rata-rata penerimaan tidak berubah oleh adjustment.
        $adjustment = $service->recordAdjustment(
            (int) $project->id, (int) $material->id, null,
            '-3.0000', $service->averageCost((int) $project->id, (int) $material->id, 'IDR'),
            'IDR', '2026-03-15',
            'App\Domains\Procurement\Models\StockOpname', 77001, $actor, 'Selisih opname 2026-03',
        );

        $this->assertSame(StockMovement::TYPE_ADJUSTMENT, $adjustment->type);
        $this->assertSame('-3.0000', (string) $adjustment->quantity);
        $this->assertSame('-300.00', $adjustment->computedTotal());
        $this->assertSame('7.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('100.0000', $service->averageCost((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertSame('700.00', $service->stockValue((int) $project->id, (int) $material->id, 'IDR'));

        // Adjustment generik ter-audit satu baris created oleh observer.
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', StockMovement::class)
            ->where('auditable_id', $adjustment->id)
            ->where('event', 'created')
            ->count());

        // Adjustment yang membuat saldo negatif ditolak sebelum tulis.
        try {
            $service->recordAdjustment(
                (int) $project->id, (int) $material->id, null,
                '-8.0000', '100.0000', 'IDR', '2026-03-16',
                'App\Domains\Procurement\Models\StockOpname', 77001, $actor,
            );
            $this->fail('Adjustment yang membuat saldo negatif harus STOCK_INSUFFICIENT.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_INSUFFICIENT', $e->getMessage());
        }

        $this->assertSame(2, StockMovement::query()->count());

        // Pool yang hanya punya adjustment bernilai 0 (C-6).
        $otherMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_active' => true, 'is_critical' => false,
        ]);
        $service->recordAdjustment(
            (int) $project->id, (int) $otherMaterial->id, null,
            '5.0000', '0.0000', 'IDR', '2026-03-15',
            'App\Domains\Procurement\Models\StockOpname', 77002, $actor,
        );

        $this->assertSame('5.0000', $service->onHandQuantity((int) $project->id, (int) $otherMaterial->id, 'IDR'));
        $this->assertSame('0.0000', $service->averageCost((int) $project->id, (int) $otherMaterial->id, 'IDR'));
        $this->assertSame('0.00', $service->stockValue((int) $project->id, (int) $otherMaterial->id, 'IDR'));
    }

    public function test_record_adjustment_rejects_closed_or_undefined_period_and_zero_quantity(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockService::class);

        // Kuantitas nol ditolak ValidationException field quantity.
        try {
            $service->recordAdjustment(
                (int) $project->id, (int) $material->id, null,
                '0.0000', '0.0000', 'IDR', '2026-03-15',
                'App\Domains\Procurement\Models\StockOpname', 77011, $actor,
            );
            $this->fail('Adjustment quantity nol harus ValidationException field quantity.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        // Tanggal adjustment tanpa baris periode -> PERIOD_NOT_DEFINED
        // (fail-closed gerbang ensureOpen C-7), tanpa movement tertulis.
        try {
            $service->recordAdjustment(
                (int) $project->id, (int) $material->id, null,
                '5.0000', '0.0000', 'IDR', '2026-05-15',
                'App\Domains\Procurement\Models\StockOpname', 77011, $actor,
            );
            $this->fail('Adjustment pada bulan tanpa periode harus PERIOD_NOT_DEFINED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_NOT_DEFINED', $e->getMessage());
        }

        // Periode bulan adjustment Closed -> PERIOD_CLOSED, tanpa
        // movement tertulis.
        $this->openPeriod($company, $branch, $project, 2026, 4, ProjectPeriod::STATUS_CLOSED);
        try {
            $service->recordAdjustment(
                (int) $project->id, (int) $material->id, null,
                '5.0000', '0.0000', 'IDR', '2026-04-15',
                'App\Domains\Procurement\Models\StockOpname', 77011, $actor,
            );
            $this->fail('Adjustment pada periode Closed harus PERIOD_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }

        // Seluruh penolakan tidak menulis movement maupun audit.
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', StockMovement::class)
            ->count());
    }

    public function test_filament_create_stock_out_persists_movement_via_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $actor->givePermissionTo(['procurement.stock-movements.view', 'procurement.stock-movements.create']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockService::class);
        $poLine = $this->purchaseOrderLine($company, $branch, $project, $material);
        $receiptLine = $this->receiptLine($company, $branch, $project, $poLine);
        $service->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            '10.0000', '100.00', 'IDR', '2026-03-05',
            (int) $poLine->id, (int) $receiptLine->id, (int) $receiptLine->goods_receipt_id, $actor,
        );

        $this->get('/admin/stock-movements')->assertOk();
        $this->get('/admin/stock-movements/create')->assertOk();

        Livewire::test(CreateStockMovement::class)
            ->fillForm([
                'project_id' => $project->id,
                'material_id' => $material->id,
                'rab_item_id' => $rabItem->id,
                'currency_code' => 'IDR',
                'movement_date' => '2026-03-12',
                'quantity' => '4.0000',
                'notes' => 'Keluar ke pekerjaan',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $out = StockMovement::query()->where('type', StockMovement::TYPE_OUT)->sole();
        $this->assertSame('100.0000', (string) $out->unit_cost);
        $this->assertSame('6.0000', $service->onHandQuantity((int) $project->id, (int) $material->id, 'IDR'));
        $this->assertDatabaseHas('stock_movements', [
            'project_id' => $project->id,
            'material_id' => $material->id,
            'rab_item_id' => $rabItem->id,
            'type' => StockMovement::TYPE_OUT,
            'currency_code' => 'IDR',
        ]);
    }

    /**
     * Skenario dasar KNS/JKT/PRJ001 dengan material biasa aktif se-scope,
     * satu RabItem proyek, dan aktor se-scope strict.
     *
     * @return array{Company, Branch, Project, Unit, Material, RabItem, User}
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
        $item = $this->rabItemForProject($company, $branch, $project, $unit);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $material, $item, $actor];
    }

    private function rabItemForProject(Company $company, Branch $branch, Project $project, Unit $unit): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'unit_id' => $unit->id, 'volume' => '100.0000', 'unit_price' => '500000.00',
        ]);
    }

    private function rabItemForOtherProject(Company $company, Branch $branch, Unit $unit): RabItem
    {
        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
        ]);

        return $this->rabItemForProject($company, $branch, $otherProject, $unit);
    }

    /**
     * Baris penerimaan nyata (factory Task 7) untuk rujukan
     * goods_receipt_line_id movement masuk: header Draft baru per
     * baris agar FK stock_movements.goods_receipt_line_id (C-3)
     * terpenuhi relasi nyata, bukan integer arbitrer Task 6.
     */
    private function receiptLine(Company $company, Branch $branch, Project $project, PurchaseOrderLine $poLine): GoodsReceiptLine
    {
        $goodsReceipt = GoodsReceipt::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'purchase_order_id' => $poLine->purchase_order_id,
            'received_date' => '2026-03-05',
        ]);

        return GoodsReceiptLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'goods_receipt_id' => $goodsReceipt->id,
            'purchase_order_line_id' => $poLine->id,
            'quantity' => '10.0000',
        ]);
    }

    /**
     * Baris PO material nyata (factory Task 3) sebagai rujukan
     * purchase_order_line_id movement masuk.
     */
    private function purchaseOrderLine(Company $company, Branch $branch, Project $project, Material $material): PurchaseOrderLine
    {
        $purchaseOrder = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);

        return PurchaseOrderLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'purchase_order_id' => $purchaseOrder->id,
            'material_id' => $material->id, 'unit_id' => $material->unit_id,
        ]);
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, int $year, int $month, string $status = ProjectPeriod::STATUS_OPEN): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'year' => $year, 'month' => $month, 'status' => $status,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function issuePayload(Project $project, Material $material, RabItem $rabItem, array $overrides = []): array
    {
        return array_merge([
            'project_id' => $project->id,
            'material_id' => $material->id,
            'rab_item_id' => $rabItem->id,
            'quantity' => '1.0000',
            'currency_code' => 'IDR',
            'movement_date' => '2026-03-12',
            'notes' => null,
        ], $overrides);
    }
}
