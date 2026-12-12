<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use App\Domains\Master\Support\PermissionCatalog;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolesPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_roles_are_exactly_the_nine_canonical_roles(): void
    {
        $this->seed(\Database\Seeders\RolesPermissionsSeeder::class);

        $this->assertSame(
            ['Direksi', 'Engineering', 'K3', 'Keuangan', 'Logistik/Gudang', 'Pelaksanaan/Site', 'Project Manager', 'Quality Control', 'SDM Lapangan'],
            \App\Domains\Master\Models\Role::query()->orderBy('name')->pluck('name')->all()
        );
    }

    public function test_inactive_user_cannot_access_filament_panel(): void
    {
        $user = User::factory()->create(['is_active' => false]);
        $this->actingAs($user)->get('/admin')->assertForbidden();
    }

    public function test_branch_a_manager_sees_only_own_branch_users(): void
    {
        $company = Company::factory()->create();
        $a = Branch::factory()->create(['company_id' => $company->id]);
        $b = Branch::factory()->create(['company_id' => $company->id]);
        User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id, 'name' => 'andi']);
        User::factory()->create(['company_id' => $company->id, 'branch_id' => $b->id, 'name' => 'budi']);

        $managerA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id]);
        $this->useCompanyContext($managerA);

        // Query tanpa filter cabang eksplisit: global scope hanya memperlihatkan cabang A.
        $this->assertEqualsCanonicalizing(['andi', $managerA->name], User::query()->pluck('name')->all());
    }

    public function test_only_direksi_is_seeded_with_platform_manage_permissions(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $direksi = Role::query()->where('name', 'Direksi')->firstOrFail();
        $this->assertTrue($direksi->hasPermissionTo('platform.companies.manage'));
        $this->assertTrue($direksi->hasPermissionTo('platform.branches.manage'));
        $this->assertTrue($direksi->hasPermissionTo('platform.users.manage'));
        $this->assertTrue($direksi->hasPermissionTo('platform.roles.manage'));
        $this->assertEqualsCanonicalizing(PermissionCatalog::all(), $direksi->permissions()->pluck('name')->all());

        Role::query()->where('name', '!=', 'Direksi')->get()->each(function (Role $role): void {
            $this->assertFalse($role->hasPermissionTo('platform.companies.manage'), $role->name);
            $this->assertFalse($role->hasPermissionTo('platform.branches.manage'), $role->name);
            $this->assertFalse($role->hasPermissionTo('platform.users.manage'), $role->name);
            $this->assertFalse($role->hasPermissionTo('platform.roles.manage'), $role->name);
            $this->assertTrue($role->hasPermissionTo('approvals.requests.approve'), $role->name);
        });
    }

    public function test_platform_admin_can_open_user_and_role_resources(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $admin = User::factory()->create([
            'company_id' => null,
            'branch_id' => null,
            'is_active' => true,
        ]);
        $admin->assignRole('Direksi');

        $this->actingAs($admin)->get('/admin/users')->assertOk();
        $this->actingAs($admin)->get('/admin/users/create')->assertOk();
        $this->actingAs($admin)->get('/admin/roles')->assertOk();
        $this->actingAs($admin)->get('/admin/roles/create')->assertOk();
    }

    public function test_user_policy_within_scope_isolates_other_branch_and_company(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $branchB = Branch::factory()->create(['company_id' => $company->id]);
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

        $managerA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $managerA->givePermissionTo('platform.users.manage');

        $userB = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchB->id]);
        $userOtherCompany = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id]);

        $this->assertTrue($managerA->can('view', $managerA));
        $this->assertFalse($managerA->can('view', $userB));
        $this->assertFalse($managerA->can('view', $userOtherCompany));
    }

    public function test_foundation_admin_seeder_creates_platform_admin_without_company(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $branchUser = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($branchUser);

        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        app(\App\Domains\Platform\Support\CompanyContext::class)->set(null, null, null);
        $admin = User::query()->where('email', 'admin@manpro.local')->firstOrFail();

        $this->assertNull($admin->company_id);
        $this->assertNull($admin->branch_id);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->hasRole('Direksi'));
        $this->assertSame(1, User::query()->where('email', 'admin@manpro.local')->count());
    }

    public function test_gate_before_only_bypasses_platform_account_without_company(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();

        $companyBoundDireksi = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
        ]);
        $companyBoundDireksi->assignRole('Direksi');

        $platformDireksi = User::factory()->create([
            'company_id' => null,
            'branch_id' => null,
        ]);
        $platformDireksi->assignRole('Direksi');

        // Ability yang tidak dimiliki peran mana pun: hanya Gate::before yang bisa meloloskannya.
        $this->assertFalse($companyBoundDireksi->can('platform.unassigned.ability'));
        $this->assertTrue($platformDireksi->can('platform.unassigned.ability'));
    }
}
