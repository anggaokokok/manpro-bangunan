<?php

namespace Tests\Feature\Master;

use App\Domains\Master\Filament\Resources\Pages\CreateWorkItem;
use App\Domains\Master\Models\AhspLine;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Master\Models\WorkItemCategory;
use App\Domains\Master\Support\PermissionCatalog;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkItemAhspTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_ahsp_unit_price_sums_all_lines_with_bcmath(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
        $unit2 = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'kg']);
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
        $workItem = WorkItem::factory()->create([
            'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id, 'name' => 'Pekerjaan beton',
        ]);
        AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Semen', 'coefficient' => '0.5000', 'unit_id' => $unit2->id, 'unit_price' => '100000.00']);
        AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Pasir', 'coefficient' => '2.0000', 'unit_id' => $unit->id, 'unit_price' => '25000.00']);

        // 0.5 × 100000 + 2 × 25000 = 100000
        $this->assertSame('100000.00', $workItem->fresh()->ahspUnitPrice());
    }

    public function test_ahsp_unit_price_normalizes_only_at_end_with_half_up(): void
    {
        // Test diskriminan Paket A (normalisasi final): per baris lama
        // truncate scale-2 menghasilkan 33.33 x 3 = 99.99; eksak tiap
        // baris 0.3333 x 100.01 = 33.333333, total 99.999999 dibulatkan
        // half-up sekali di akhir menjadi 100.00.
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
        $workItem = WorkItem::factory()->create([
            'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id, 'name' => 'Pekerjaan diskriminan',
        ]);

        foreach (['Semen', 'Pasir', 'Batu'] as $name) {
            AhspLine::factory()->create([
                'work_item_id' => $workItem->id, 'name' => $name,
                'coefficient' => '0.3333', 'unit_id' => $unit->id, 'unit_price' => '100.01',
            ]);
        }

        $this->assertSame('100.00', $workItem->fresh()->ahspUnitPrice());
    }

    public function test_work_item_without_lines_has_zero_ahsp_price(): void
    {
        $company = Company::factory()->create();
        $workItem = WorkItem::factory()->create(['company_id' => $company->id]);
        $this->assertSame('0.00', $workItem->ahspUnitPrice());
    }

    public function test_work_item_requires_unit_and_category(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);
        WorkItem::factory()->create(['unit_id' => null]);
    }

    public function test_branch_bound_user_with_permission_cannot_view_other_branch_work_item(): void
    {
        $company = Company::factory()->create();
        $a = Branch::factory()->create(['company_id' => $company->id]);
        $b = Branch::factory()->create(['company_id' => $company->id]);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
        WorkItem::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id, 'unit_id' => $unit->id, 'category_id' => $category->id, 'name' => 'Pekerjaan A']);
        WorkItem::factory()->create(['company_id' => $company->id, 'branch_id' => $b->id, 'unit_id' => $unit->id, 'category_id' => $category->id, 'name' => 'Pekerjaan B']);

        $userA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id]);

        // Ruling P-19: user penguji diberi tepat permission yang relevan
        // (tanpa peran Direksi) agar kegagalan can('view') benar-benar
        // karena scope cabang, bukan karena permission hilang.
        $userA->givePermissionTo('master.work-items.view');

        $this->useCompanyContext($userA);

        $this->assertSame(['Pekerjaan A'], WorkItem::query()->pluck('name')->all());

        $workItemA = WorkItem::query()->where('name', 'Pekerjaan A')->first();
        $workItemB = WorkItem::query()->withoutGlobalScopes()->where('name', 'Pekerjaan B')->first();

        // Kontrol positif: permission ada dan record se-cabang boleh dilihat.
        $this->assertTrue($userA->can('view', $workItemA));
        $this->assertFalse($userA->can('view', $workItemB));
    }

    public function test_branch_bound_user_with_permission_cannot_view_other_branch_work_item_category(): void
    {
        $company = Company::factory()->create();
        $a = Branch::factory()->create(['company_id' => $company->id]);
        $b = Branch::factory()->create(['company_id' => $company->id]);
        WorkItemCategory::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id, 'name' => 'Kategori A']);
        WorkItemCategory::factory()->create(['company_id' => $company->id, 'branch_id' => $b->id, 'name' => 'Kategori B']);

        $userA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id]);
        $userA->givePermissionTo('master.work-item-categories.view');

        $this->useCompanyContext($userA);

        $this->assertSame(['Kategori A'], WorkItemCategory::query()->pluck('name')->all());

        $categoryA = WorkItemCategory::query()->where('name', 'Kategori A')->first();
        $categoryB = WorkItemCategory::query()->withoutGlobalScopes()->where('name', 'Kategori B')->first();

        $this->assertTrue($userA->can('view', $categoryA));
        $this->assertFalse($userA->can('view', $categoryB));
    }

    public function test_work_item_code_unique_per_company_but_not_across_companies(): void
    {
        $c1 = Company::factory()->create();
        $c2 = Company::factory()->create();
        WorkItem::factory()->create(['company_id' => $c1->id, 'code' => 'WI-01']);

        // Kode sama pada company berbeda berhasil (sisi lintas-company).
        $other = WorkItem::factory()->create(['company_id' => $c2->id, 'code' => 'WI-01']);
        $this->assertSame('WI-01', $other->code);
        $this->assertSame((int) $c2->id, (int) $other->company_id);

        // Duplikat se-company ditolak unique (company_id, code).
        $this->expectException(QueryException::class);
        WorkItem::factory()->create(['company_id' => $c1->id, 'code' => 'WI-01']);
    }

    public function test_archived_work_item_code_cannot_be_reused_within_same_company(): void
    {
        // Unique kode bersifat permanen termasuk baris terarsip/soft-deleted.
        $company = Company::factory()->create();
        $workItem = WorkItem::factory()->create(['company_id' => $company->id, 'code' => 'WI-ARC']);

        $workItem->delete();

        $this->expectException(QueryException::class);
        WorkItem::factory()->create(['company_id' => $company->id, 'code' => 'WI-ARC']);
    }

    public function test_work_item_category_name_unique_per_company(): void
    {
        $c1 = Company::factory()->create();
        $c2 = Company::factory()->create();
        WorkItemCategory::factory()->create(['company_id' => $c1->id, 'name' => 'Beton']);

        $other = WorkItemCategory::factory()->create(['company_id' => $c2->id, 'name' => 'Beton']);
        $this->assertSame('Beton', $other->name);

        $this->expectException(QueryException::class);
        WorkItemCategory::factory()->create(['company_id' => $c1->id, 'name' => 'Beton']);
    }

    public function test_work_item_default_currency_code_is_idr(): void
    {
        // Ruling: unit_price AhspLine didenominasi currency_code milik
        // WorkItem induk, default IDR.
        $workItem = WorkItem::factory()->create();
        $this->assertSame('IDR', $workItem->fresh()->currency_code);
    }

    public function test_ahsp_line_changes_write_exactly_one_audit_row_per_change(): void
    {
        $company = Company::factory()->create();
        $workItem = WorkItem::factory()->create(['company_id' => $company->id]);
        $line = AhspLine::factory()->create(['work_item_id' => $workItem->id, 'coefficient' => '1.0000']);

        $rowsForLine = fn (): int => AuditLog::query()
            ->where('auditable_type', AhspLine::class)
            ->where('auditable_id', $line->id)
            ->count();

        $this->assertSame(1, $rowsForLine());

        $line->update(['coefficient' => '2.5000']);
        $this->assertSame(2, $rowsForLine());

        $rowsForWorkItem = fn (): int => AuditLog::query()
            ->where('auditable_type', WorkItem::class)
            ->where('auditable_id', $workItem->id)
            ->count();

        $this->assertSame(1, $rowsForWorkItem());

        $workItem->update(['name' => 'Pekerjaan beton revisi']);
        $this->assertSame(2, $rowsForWorkItem());
    }

    public function test_force_deleting_work_item_cascades_ahsp_lines(): void
    {
        $company = Company::factory()->create();
        $workItem = WorkItem::factory()->create(['company_id' => $company->id]);
        AhspLine::factory()->create(['work_item_id' => $workItem->id]);

        $workItem->forceDelete();

        $this->assertSame(0, AhspLine::query()->where('work_item_id', $workItem->id)->count());
    }

    public function test_permission_catalog_contains_work_item_permissions(): void
    {
        $expected = [
            'master.work-item-categories.view',
            'master.work-item-categories.create',
            'master.work-item-categories.update',
            'master.work-item-categories.delete',
            'master.work-items.view',
            'master.work-items.create',
            'master.work-items.update',
            'master.work-items.delete',
        ];

        foreach ($expected as $permission) {
            $this->assertContains($permission, PermissionCatalog::all());
        }
    }

    public function test_all_work_item_resources_are_registered_in_panel(): void
    {
        $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $direksi->assignRole('Direksi');

        foreach (['/admin/work-item-categories', '/admin/work-items'] as $url) {
            $this->actingAs($direksi)->get($url)->assertOk();
        }
    }

    public function test_filament_create_work_item_with_ahsp_repeater_persists_lines_and_final_price(): void
    {
        // Paket G (+A): create WorkItem lewat repeater AHSP UI —
        // baris tersimpan dan ahspUnitPrice() memakai normalisasi
        // final half-up (3 x 0.3333 x 100.01 -> 100.00, bukan 99.99).
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);

        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('master.work-items.view');
        $actor->givePermissionTo('master.work-items.create');
        $this->actingAs($actor);

        $this->get('/admin/work-items/create')->assertOk();

        $line = static fn (string $name): array => [
            'name' => $name,
            'coefficient' => '0.3333',
            'unit_id' => $unit->id,
            'unit_price' => '100.01',
        ];

        Livewire::test(CreateWorkItem::class)
            ->fillForm([
                'code' => 'WI-UI-01',
                'name' => 'Pekerjaan UI',
                'unit_id' => $unit->id,
                'category_id' => $category->id,
                'currency_code' => 'IDR',
                'is_active' => true,
                'ahspLines' => [$line('Semen'), $line('Pasir'), $line('Batu')],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $workItem = WorkItem::query()->where('code', 'WI-UI-01')->firstOrFail();

        $this->assertSame($company->id, (int) $workItem->company_id);
        $this->assertSame(3, $workItem->ahspLines()->count());
        $this->assertSame('100.00', $workItem->ahspUnitPrice());
    }

    public function test_work_item_create_and_edit_pages_render(): void
    {
        $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $direksi->assignRole('Direksi');
        $workItem = WorkItem::factory()->create();
        AhspLine::factory()->create(['work_item_id' => $workItem->id]);

        $this->actingAs($direksi)->get('/admin/work-items/create')->assertOk();
        $this->actingAs($direksi)->get("/admin/work-items/{$workItem->id}/edit")->assertOk();
        $this->actingAs($direksi)->get('/admin/work-item-categories/create')->assertOk();
    }
}
