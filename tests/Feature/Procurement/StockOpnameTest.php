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
use App\Domains\Procurement\Filament\Resources\Pages\CreateStockOpname;
use App\Domains\Procurement\Filament\Resources\Pages\ViewStockOpname;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Models\StockOpname;
use App\Domains\Procurement\Services\StockOpnameService;
use App\Domains\Procurement\Services\StockService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class StockOpnameTest extends TestCase
{
    use RefreshDatabase;

    public function test_finalize_creates_signed_adjustment_movements_from_counted_difference(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $stock = app(StockService::class);

        // Saldo sistem pool IDR material 25.0000: penerimaan 30 lewat
        // recordReceiptIn (pola Task 6) lalu issue keluar 5 ke RabItem.
        $this->stockIn($company, $branch, $project, $material, '30.0000', '100.00', $actor);
        $stock->issue([
            'project_id' => $project->id, 'material_id' => $material->id,
            'rab_item_id' => $rabItem->id, 'quantity' => '5.0000',
            'currency_code' => 'IDR', 'movement_date' => '2026-03-12',
        ], $actor);
        $this->assertSame('25.0000', $stock->onHandQuantity($project->id, $material->id, 'IDR'));

        $opname = app(StockOpnameService::class)->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '24.0000']],
        ], $actor);
        $this->assertSame('25.0000', $opname->lines->first()->system_quantity);

        app(StockOpnameService::class)->finalize($opname->id, $actor);

        $this->assertSame('Finalized', $opname->fresh()->status);
        $movement = StockMovement::query()->where('type', 'adjustment')->sole();
        $this->assertSame('-1.0000', $movement->quantity); // bcsub bertanda skala 4
        $this->assertSame(StockOpname::class, $movement->source_type);
        $this->assertSame($opname->id, $movement->source_id);
        $this->assertSame('24.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));

        // Adjustment dinilai dari rata-rata pool saat finalize; snapshot
        // baris diperbarui ke saldo finalize; delta turunan konsisten.
        $this->assertSame('100.0000', (string) $movement->unit_cost);
        $this->assertSame('2026-03-15', $movement->movement_date->format('Y-m-d'));
        $line = $opname->fresh()->lines()->sole();
        $this->assertSame('25.0000', $line->system_quantity);
        $this->assertSame('-1.0000', $line->deltaQuantity());
        $this->assertSame((int) $actor->id, (int) $opname->fresh()->finalized_by);
        $this->assertNotNull($opname->fresh()->finalized_at);
        $this->assertSame(1, $this->stockOpnameAuditCount($opname->id, 'finalized'));
        $this->assertSame(0, $this->stockOpnameAuditCount($opname->id, 'updated'));
        // Audit movement adjustment mengikuti pola StockService existing
        // (observer generik `created`, tanpa audit manual dobel).
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', StockMovement::class)
            ->where('auditable_id', $movement->id)
            ->where('event', 'created')
            ->count());
    }

    public function test_archived_material_and_foreign_rab_item_are_rejected_for_new_lines(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(StockOpnameService::class);

        // Material nonaktif (pola anti-arsip untuk baris baru).
        $inactive = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_active' => false, 'is_critical' => false,
        ]);
        try {
            $service->createDraft([
                'project_id' => $project->id, 'opname_date' => '2026-03-15',
                'lines' => [['material_id' => $inactive->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000']],
            ], $actor);
            $this->fail('Material nonaktif harus MATERIAL_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('MATERIAL_NOT_USABLE', $e->getMessage());
        }

        // RabItem milik proyek lain untuk baris opname proyek ini.
        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
            'status' => Project::STATUS_ACTIVE,
        ]);
        $foreignRabItem = $this->rabItemForProject($company, $branch, $otherProject, $unit);
        try {
            $service->createDraft([
                'project_id' => $project->id, 'opname_date' => '2026-03-15',
                'lines' => [[
                    'material_id' => $material->id, 'rab_item_id' => $foreignRabItem->id,
                    'currency_code' => 'IDR', 'counted_quantity' => '1.0000',
                ]],
            ], $actor);
            $this->fail('RabItem proyek lain harus RAB_ITEM_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_ITEM_NOT_USABLE', $e->getMessage());
        }
        $this->assertSame(0, StockOpname::query()->count());
    }

    public function test_finalize_is_one_shot_and_period_checked_before_any_movement(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $this->openPeriod($company, $branch, $project, 2026, 4, ProjectPeriod::STATUS_CLOSED);
        $this->stockIn($company, $branch, $project, $material, '10.0000', '100.00', $actor);
        $service = app(StockOpnameService::class);

        $opname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '9.0000']],
        ], $actor);
        $service->finalize($opname->id, $actor);
        $this->assertSame(1, StockMovement::query()->where('type', 'adjustment')->count());

        // Finalize kedua -> STOCK_OPNAME_NOT_DRAFT dan jumlah adjustment
        // tidak bertambah (adjustment tidak pernah terbit dua kali).
        try {
            $service->finalize($opname->id, $actor);
            $this->fail('Finalize kedua harus STOCK_OPNAME_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_OPNAME_NOT_DRAFT', $e->getMessage());
        }
        $this->assertSame(1, StockMovement::query()->where('type', 'adjustment')->count());

        // Baris dengan counted == system tidak menulis movement adjustment.
        $zeroOpname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-16',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '9.0000']],
        ], $actor);
        $service->finalize($zeroOpname->id, $actor);
        $this->assertSame('Finalized', $zeroOpname->fresh()->status);
        $this->assertSame(1, StockMovement::query()->where('type', 'adjustment')->count());
        $this->assertSame('0.0000', $zeroOpname->fresh()->lines()->sole()->deltaQuantity());

        // Opname lain pada bulan Closed -> PERIOD_CLOSED, tetap Draft,
        // tidak ada movement dan tidak ada audit finalized.
        $closedOpname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-04-10',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000']],
        ], $actor);
        try {
            $service->finalize($closedOpname->id, $actor);
            $this->fail('Finalize pada periode Closed harus PERIOD_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }
        $this->assertSame('Draft', $closedOpname->fresh()->status);
        $this->assertSame(1, StockMovement::query()->where('type', 'adjustment')->count());
        $this->assertSame(0, $this->stockOpnameAuditCount($closedOpname->id, 'finalized'));
        $this->assertSame('9.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
    }

    public function test_positive_difference_and_zero_receipt_pool_value_zero(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $secondMaterial = $this->secondMaterial($company, $branch, $unit);

        // Pool material utama: penerimaan 10 @ 200.00 -> rata-rata 200.
        // Pool material kedua: tanpa penerimaan sama sekali -> rata-rata 0.
        $this->stockIn($company, $branch, $project, $material, '10.0000', '200.00', $actor);

        $opname = app(StockOpnameService::class)->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [
                ['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '13.0000'],
                ['material_id' => $secondMaterial->id, 'currency_code' => 'IDR', 'counted_quantity' => '5.0000'],
            ],
        ], $actor);
        app(StockOpnameService::class)->finalize($opname->id, $actor);

        $positive = StockMovement::query()
            ->where('type', 'adjustment')->where('material_id', $material->id)->sole();
        $this->assertSame('3.0000', $positive->quantity);
        $this->assertSame('200.0000', (string) $positive->unit_cost);

        $zeroPool = StockMovement::query()
            ->where('type', 'adjustment')->where('material_id', $secondMaterial->id)->sole();
        $this->assertSame('5.0000', $zeroPool->quantity);
        $this->assertSame('0.0000', (string) $zeroPool->unit_cost);

        $stock = app(StockService::class);
        $this->assertSame('13.0000', $stock->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('5.0000', $stock->onHandQuantity($project->id, $secondMaterial->id, 'IDR'));
    }

    public function test_duplicate_pool_line_and_negative_counted_are_rejected(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(StockOpnameService::class);

        // Duplikat pool (material+rab null+currency sama) dalam payload
        // ditolak sebelum tulis apa pun.
        try {
            $service->createDraft([
                'project_id' => $project->id, 'opname_date' => '2026-03-15',
                'lines' => [
                    ['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000'],
                    ['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '2.0000'],
                ],
            ], $actor);
            $this->fail('Duplikat pool harus STOCK_OPNAME_LINE_DUPLICATE.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_OPNAME_LINE_DUPLICATE', $e->getMessage());
        }
        $this->assertSame(0, StockOpname::query()->count());

        // counted_quantity negatif -> ValidationException field baris.
        try {
            $service->createDraft([
                'project_id' => $project->id, 'opname_date' => '2026-03-15',
                'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '-1.0000']],
            ], $actor);
            $this->fail('Counted negatif harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.counted_quantity', $e->errors());
        }

        // Bentuk eksponen ditolak sebelum bcmath (pola parser quantity).
        try {
            $service->createDraft([
                'project_id' => $project->id, 'opname_date' => '2026-03-15',
                'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1e2']],
            ], $actor);
            $this->fail('Counted eksponen harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.counted_quantity', $e->errors());
        }
        $this->assertSame(0, StockOpname::query()->count());

        // Pool berbeda untuk material yang sama sah (IDR + USD).
        $opname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [
                ['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000'],
                ['material_id' => $material->id, 'currency_code' => 'USD', 'counted_quantity' => '2.0000'],
            ],
        ], $actor);
        $this->assertSame(2, $opname->lines()->count());
    }

    public function test_multi_rab_same_pool_lines_are_rejected_on_create_and_replace(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(StockOpnameService::class);
        $secondRabItem = $this->rabItemForProject($company, $branch, $project, $unit);

        // Kunci duplikat = pool material+currency: dua baris sepool
        // yang hanya berbeda rab_item_id (atribusi) tetap ditolak
        // pada createDraft, sebelum tulis apa pun.
        try {
            $service->createDraft([
                'project_id' => $project->id, 'opname_date' => '2026-03-15',
                'lines' => [
                    ['material_id' => $material->id, 'rab_item_id' => $rabItem->id, 'currency_code' => 'IDR', 'counted_quantity' => '60.0000'],
                    ['material_id' => $material->id, 'rab_item_id' => $secondRabItem->id, 'currency_code' => 'IDR', 'counted_quantity' => '40.0000'],
                ],
            ], $actor);
            $this->fail('Dua baris sepool beda RabItem harus STOCK_OPNAME_LINE_DUPLICATE.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_OPNAME_LINE_DUPLICATE', $e->getMessage());
        }
        $this->assertSame(0, StockOpname::query()->count());

        // Jalur replaceLines (resolveLines yang sama) juga menolak,
        // dan baris Draft lama tak berubah.
        $opname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $material->id, 'rab_item_id' => $rabItem->id, 'currency_code' => 'IDR', 'counted_quantity' => '10.0000']],
        ], $actor);
        try {
            $service->replaceLines($opname->id, [
                ['material_id' => $material->id, 'rab_item_id' => $rabItem->id, 'currency_code' => 'IDR', 'counted_quantity' => '60.0000'],
                ['material_id' => $material->id, 'rab_item_id' => $secondRabItem->id, 'currency_code' => 'IDR', 'counted_quantity' => '40.0000'],
            ], $actor);
            $this->fail('ReplaceLines dua baris sepool beda RabItem harus STOCK_OPNAME_LINE_DUPLICATE.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_OPNAME_LINE_DUPLICATE', $e->getMessage());
        }
        $line = $opname->fresh()->lines()->sole();
        $this->assertSame('10.0000', $line->counted_quantity);
        $this->assertSame((int) $rabItem->id, (int) $line->rab_item_id);
    }

    public function test_single_rab_line_counts_total_pool_at_finalize(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $this->stockIn($company, $branch, $project, $material, '100.0000', '100.00', $actor);
        $service = app(StockOpnameService::class);

        // Satu baris ber-RabItem tetap menghitung pool total proyek
        // (rab hanya atribusi): snapshot 100, bukan sub-pool RabItem.
        $opname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $material->id, 'rab_item_id' => $rabItem->id, 'currency_code' => 'IDR', 'counted_quantity' => '90.0000']],
        ], $actor);
        $this->assertSame('100.0000', $opname->lines()->sole()->system_quantity);

        $service->finalize($opname->id, $actor);

        $movement = StockMovement::query()->where('type', 'adjustment')->sole();
        $this->assertSame('-10.0000', $movement->quantity);
        $this->assertSame((int) $rabItem->id, (int) $movement->rab_item_id);
        $this->assertSame('90.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
        $this->assertSame('100.0000', $opname->fresh()->lines()->sole()->system_quantity);
    }

    public function test_closed_project_rejects_create_and_finalize(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockOpnameService::class);

        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJCLS',
            'status' => Project::STATUS_CLOSED,
        ]);

        try {
            $service->createDraft([
                'project_id' => $closedProject->id, 'opname_date' => '2026-03-15',
                'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000']],
            ], $actor);
            $this->fail('Create pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, StockOpname::query()->count());

        // Finalize ditolak Closed (preseden pertama) sesudah proyek ditutup.
        $opname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000']],
        ], $actor);
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        try {
            $service->finalize($opname->id, $actor);
            $this->fail('Finalize pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame('Draft', $opname->fresh()->status);
        $this->assertSame(0, StockMovement::query()->where('type', 'adjustment')->count());
    }

    public function test_second_open_opname_for_same_project_is_rejected_until_first_finalized(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $service = app(StockOpnameService::class);

        $first = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '0.0000']],
        ], $actor);

        // C-11: tidak boleh ada dua opname OPEN (Draft) untuk proyek sama.
        try {
            $service->createDraft([
                'project_id' => $project->id, 'opname_date' => '2026-03-20',
                'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000']],
            ], $actor);
            $this->fail('Opname OPEN kedua harus STOCK_OPNAME_ALREADY_OPEN.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_OPNAME_ALREADY_OPEN', $e->getMessage());
        }
        $this->assertSame(1, StockOpname::query()->count());

        // Sesudah pertama Finalized, opname berikutnya boleh dibuat.
        $service->finalize($first->id, $actor);
        $second = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-20',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000']],
        ], $actor);
        $this->assertSame('Draft', $second->status);
        $this->assertSame(2, StockOpname::query()->count());
    }

    public function test_replace_lines_only_on_draft_and_finalize_recomputes_system_snapshot(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $stock = app(StockService::class);
        $this->stockIn($company, $branch, $project, $material, '25.0000', '100.00', $actor);
        $service = app(StockOpnameService::class);

        $opname = $service->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '20.0000']],
        ], $actor);

        // Ganti baris Draft: counted berubah, snapshot awal dihitung ulang
        // dari saldo saat baris ditulis (masih 25).
        $service->replaceLines($opname->id, [
            ['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '22.0000'],
        ], $actor);
        $line = $opname->fresh()->lines()->sole();
        $this->assertSame('22.0000', $line->counted_quantity);
        $this->assertSame('25.0000', $line->system_quantity);

        // Movement antar-Draft dan finalize mengubah saldo sistem ke 20;
        // finalize menghitung ulang dari ledger kini, bukan snapshot buat.
        $stock->issue([
            'project_id' => $project->id, 'material_id' => $material->id,
            'rab_item_id' => $rabItem->id, 'quantity' => '5.0000',
            'currency_code' => 'IDR', 'movement_date' => '2026-03-16',
        ], $actor);
        $service->finalize($opname->id, $actor);

        $line = $opname->fresh()->lines()->sole();
        $this->assertSame('20.0000', $line->system_quantity);
        $this->assertSame('2.0000', $line->deltaQuantity());
        $movement = StockMovement::query()->where('type', 'adjustment')->sole();
        $this->assertSame('2.0000', $movement->quantity);
        $this->assertSame('22.0000', $stock->onHandQuantity($project->id, $material->id, 'IDR'));

        // replaceLines pada opname Finalized ditolak.
        try {
            $service->replaceLines($opname->id, [
                ['material_id' => $material->id, 'currency_code' => 'IDR', 'counted_quantity' => '1.0000'],
            ], $actor);
            $this->fail('ReplaceLines pada Finalized harus STOCK_OPNAME_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_OPNAME_NOT_DRAFT', $e->getMessage());
        }
    }

    public function test_finalize_without_lines_is_rejected_and_stays_draft(): void
    {
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);

        $opname = app(StockOpnameService::class)->createDraft([
            'project_id' => $project->id, 'opname_date' => '2026-03-15',
            'lines' => [],
        ], $actor);

        try {
            app(StockOpnameService::class)->finalize($opname->id, $actor);
            $this->fail('Finalize tanpa baris harus STOCK_OPNAME_NO_LINES.');
        } catch (DomainException $e) {
            $this->assertSame('STOCK_OPNAME_NO_LINES', $e->getMessage());
        }
        $this->assertSame('Draft', $opname->fresh()->status);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_filament_create_stock_opname_and_finalize_action_from_view(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $material, $rabItem, $actor] = $this->scenario();
        $actor->givePermissionTo([
            'procurement.stock-opnames.view',
            'procurement.stock-opnames.create',
            'procurement.stock-opnames.update',
        ]);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3);
        $this->stockIn($company, $branch, $project, $material, '10.0000', '150.00', $actor);

        $this->get('/admin/stock-opnames/create')->assertOk();

        Livewire::test(CreateStockOpname::class)
            ->fillForm([
                'project_id' => $project->id,
                'opname_date' => '2026-03-15',
                'lines' => [[
                    'material_id' => $material->id,
                    'currency_code' => 'IDR',
                    'counted_quantity' => '9.0000',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $opname = StockOpname::query()->sole();
        $this->assertSame('Draft', $opname->status);
        $this->assertSame('10.0000', $opname->lines()->sole()->system_quantity);

        Livewire::test(ViewStockOpname::class, ['record' => $opname->id])
            ->assertActionVisible('finalize')
            ->callAction('finalize');

        $this->assertSame('Finalized', $opname->fresh()->status);
        $movement = StockMovement::query()->where('type', 'adjustment')->sole();
        $this->assertSame('-1.0000', $movement->quantity);
        $this->assertSame('9.0000', app(StockService::class)->onHandQuantity($project->id, $material->id, 'IDR'));
    }

    /**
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

    private function secondMaterial(Company $company, Branch $branch, Unit $unit): Material
    {
        return Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_active' => true, 'is_critical' => false,
        ]);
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

    /**
     * Penerimaan masuk lewat pintu yang sama dengan Task 7
     * (recordReceiptIn + baris penerimaan nyata dari factory untuk FK).
     */
    private function stockIn(Company $company, Branch $branch, Project $project, Material $material, string $quantity, string $unitPrice, User $actor): void
    {
        $poLine = $this->purchaseOrderLine($company, $branch, $project, $material);
        $receiptLine = $this->receiptLine($company, $branch, $project, $poLine);

        app(StockService::class)->recordReceiptIn(
            (int) $project->id, (int) $material->id, null,
            $quantity, $unitPrice, 'IDR', '2026-03-05',
            (int) $poLine->id, (int) $receiptLine->id, (int) $receiptLine->goods_receipt_id, $actor,
        );
    }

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

    private function stockOpnameAuditCount(int $stockOpnameId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', StockOpname::class)
            ->where('auditable_id', $stockOpnameId)
            ->where('event', $event)
            ->count();
    }
}
