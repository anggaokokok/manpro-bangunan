<?php

namespace Tests\Feature\Master;

use App\Domains\Master\Filament\Resources\Pages\CreateMaterial;
use App\Domains\Master\Filament\Resources\Pages\ListMaterials;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\MaterialCategory;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Master\Services\MaterialService;
use App\Domains\Master\Support\PermissionCatalog;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MaterialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Ruling T10: peran kanonis (termasuk Keuangan) di-seed di setUp,
        // sehingga penolakan non-Engineering terbukti karena kurangnya
        // peran Engineering — bukan karena peran/permission tidak ada.
        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_material_without_explicit_is_critical_is_rejected(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = MaterialCategory::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        try {
            app(MaterialService::class)->createMaterial([
                'company_id' => $company->id, 'code' => 'MAT-01', 'name' => 'Besi beton',
                'unit_id' => $unit->id, 'category_id' => $category->id,
                // sengaja tanpa 'is_critical'
            ], $actor);
            $this->fail('createMaterial tanpa is_critical harus ditolak.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('is_critical', $e->errors());
            $this->assertSame('Klasifikasi kritis/non-kritis material wajib diisi secara eksplisit.', $e->errors()['is_critical'][0]);
        }
    }

    public function test_material_with_explicit_false_and_true_are_both_accepted(): void
    {
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = MaterialCategory::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(MaterialService::class);

        $nonCritical = $service->createMaterial(['company_id' => $company->id, 'code' => 'MAT-02', 'name' => 'Pasir', 'unit_id' => $unit->id, 'category_id' => $category->id, 'is_critical' => false], $actor);
        $critical = $service->createMaterial(['company_id' => $company->id, 'code' => 'MAT-03', 'name' => 'Besi beton ulir', 'unit_id' => $unit->id, 'category_id' => $category->id, 'is_critical' => true], $actor);

        $this->assertFalse($nonCritical->is_critical);
        $this->assertTrue($critical->is_critical);
    }

    public function test_non_engineering_cannot_change_is_critical(): void
    {
        $company = Company::factory()->create();
        $material = Material::factory()->create(['company_id' => $company->id, 'is_critical' => false]);
        $finance = User::factory()->create(['company_id' => $company->id]);
        $finance->assignRole('Keuangan');
        // Permission relevan diberikan secara eksplisit: penolakan di bawah
        // hanya dapat disebabkan oleh ketiadaan peran Engineering.
        $finance->givePermissionTo('master.materials.set_criticality');
        $this->assertTrue($finance->hasPermissionTo('master.materials.set_criticality'));
        $this->assertFalse($finance->hasRole('Engineering'));

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(MaterialService::class)->updateCriticality($material->id, true, $finance);
    }

    public function test_engineering_can_mark_material_critical_with_audit_trail(): void
    {
        $this->seed(\Database\Seeders\RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $material = Material::factory()->create(['company_id' => $company->id, 'is_critical' => false]);
        $engineering = User::factory()->create(['company_id' => $company->id]);
        $engineering->assignRole('Engineering');
        $engineering->givePermissionTo('master.materials.set_criticality');

        $result = app(MaterialService::class)->updateCriticality($material->id, true, $engineering);

        $this->assertTrue($result->is_critical);
        $log = AuditLog::query()->where('auditable_type', Material::class)->where('auditable_id', $material->id)->where('event', 'criticality_changed')->first();
        $this->assertNotNull($log);
        $this->assertSame(0, (int) $log->before['is_critical']);
        $this->assertSame(1, (int) $log->after['is_critical']);

        // Satu baris per perubahan bisnis: tidak ada baris 'updated'
        // generik kedua untuk perubahan klasifikasi yang sama.
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', Material::class)
            ->where('auditable_id', $material->id)
            ->where('event', 'criticality_changed')
            ->count());
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', Material::class)
            ->where('auditable_id', $material->id)
            ->where('event', 'updated')
            ->count());
    }

    public function test_update_criticality_audit_uses_explicit_actor_and_material_scope_under_foreign_context(): void
    {
        // Paket B: konteks ambient berbeda (company lain) tidak boleh
        // membocorkan actor_id/scope audit; runWith material+aktor
        // eksplisit menang, dan konteks lama pulih di finally.
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $material = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'is_critical' => false,
        ]);
        // Engineering level-company (branch_id null) sah untuk material
        // branch-spesifik lewat withinScope; identitasnya tidak boleh
        // hilang hanya karena runWith memakai scope branch material.
        $engineering = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $engineering->assignRole('Engineering');
        $engineering->givePermissionTo('master.materials.set_criticality');

        $foreignCompany = Company::factory()->create();
        $foreignUser = User::factory()->create(['company_id' => $foreignCompany->id]);
        $this->useCompanyContext($foreignUser);

        $result = app(MaterialService::class)->updateCriticality($material->id, true, $engineering);

        $this->assertTrue($result->is_critical);

        $rows = AuditLog::query()
            ->where('auditable_type', Material::class)
            ->where('auditable_id', $material->id)
            ->where('event', 'criticality_changed')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame($engineering->id, (int) $rows->first()->actor_id);
        $this->assertSame($company->id, (int) $rows->first()->company_id);
        $this->assertSame($branch->id, (int) $rows->first()->branch_id);

        // Konteks ambient lama pulih setelah runWith (finally).
        $context = app(\App\Domains\Platform\Support\CompanyContext::class);
        $this->assertSame($foreignCompany->id, $context->companyId());
        $this->assertSame($foreignUser->id, $context->user()?->getAuthIdentifier());
    }

    public function test_platform_direksi_without_engineering_role_cannot_change_is_critical(): void
    {
        // Ruling P-06: updateCriticality memanggil MaterialPolicy langsung,
        // bukan Gate::before. Direksi platform (company_id null) yang lewat
        // Gate::before akan selalu lolos can(); ia tetap ditolak di sini
        // karena tidak berperan Engineering.
        $company = Company::factory()->create();
        $material = Material::factory()->create(['company_id' => $company->id, 'is_critical' => false]);
        $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $direksi->assignRole('Direksi');
        $this->assertTrue($direksi->hasPermissionTo('master.materials.set_criticality'));
        $this->assertFalse($direksi->hasRole('Engineering'));

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(MaterialService::class)->updateCriticality($material->id, true, $direksi);
    }

    public function test_filament_toggle_criticality_action_as_engineering_flips_flag_with_correct_audit_actor(): void
    {
        // Paket G (+B): aksi tandai-kritis lewat UI sebagai Engineering
        // mengubah flag dan audit actor_id adalah aktor UI tersebut.
        $company = Company::factory()->create();
        $material = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'is_critical' => false,
        ]);
        $engineering = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $engineering->assignRole('Engineering');
        $engineering->givePermissionTo('master.materials.view');
        $engineering->givePermissionTo('master.materials.set_criticality');
        $this->actingAs($engineering);

        $this->get('/admin/materials')->assertOk();

        Livewire::test(ListMaterials::class)
            ->callTableAction('toggleCriticality', $material)
            ->assertHasNoTableActionErrors();

        $this->assertTrue($material->fresh()->is_critical);

        $rows = AuditLog::query()
            ->where('auditable_type', Material::class)
            ->where('auditable_id', $material->id)
            ->where('event', 'criticality_changed')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame($engineering->id, (int) $rows->first()->actor_id);
    }

    public function test_filament_create_material_submit_with_explicit_non_critical_persists_false(): void
    {
        // Paket G: create submit Material dengan is_critical=0 eksplisit
        // tersimpan false di DB (bukan default diam-diam).
        $company = Company::factory()->create();
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $category = MaterialCategory::factory()->create(['company_id' => $company->id]);

        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('master.materials.view');
        $actor->givePermissionTo('master.materials.create');
        $this->actingAs($actor);

        $this->get('/admin/materials/create')->assertOk();

        Livewire::test(CreateMaterial::class)
            ->fillForm([
                'code' => 'MAT-UI-01',
                'name' => 'Material UI',
                'unit_id' => $unit->id,
                'category_id' => $category->id,
                'is_critical' => 0,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $material = Material::query()->where('code', 'MAT-UI-01')->firstOrFail();
        $this->assertSame($company->id, (int) $material->company_id);
        $this->assertFalse($material->is_critical);
    }

    public function test_permission_catalog_contains_material_master_permissions(): void
    {
        $expected = [
            'master.units.view',
            'master.units.create',
            'master.units.update',
            'master.units.delete',
            'master.categories.view',
            'master.categories.create',
            'master.categories.update',
            'master.categories.delete',
            'master.materials.view',
            'master.materials.create',
            'master.materials.update',
            'master.materials.delete',
            'master.materials.set_criticality',
        ];

        foreach ($expected as $permission) {
            $this->assertContains($permission, PermissionCatalog::all());
        }
    }

    public function test_all_material_resources_are_registered_in_panel(): void
    {
        $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $direksi->assignRole('Direksi');

        foreach (['/admin/units', '/admin/material-categories', '/admin/materials'] as $url) {
            $this->actingAs($direksi)->get($url)->assertOk();
        }
    }

    public function test_material_create_and_edit_pages_render(): void
    {
        $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $direksi->assignRole('Direksi');
        $material = Material::factory()->create(['is_critical' => false]);

        $this->actingAs($direksi)->get('/admin/materials/create')->assertOk();
        $this->actingAs($direksi)->get("/admin/materials/{$material->id}/edit")->assertOk();
        $this->actingAs($direksi)->get('/admin/units/create')->assertOk();
        $this->actingAs($direksi)->get('/admin/material-categories/create')->assertOk();
    }
}
