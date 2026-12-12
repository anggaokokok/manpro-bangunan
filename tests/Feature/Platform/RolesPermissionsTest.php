<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use App\Domains\Master\Support\PermissionCatalog;
use App\Domains\Master\Filament\Resources\Pages\CreateUser;
use App\Domains\Master\Filament\Resources\Pages\EditUser;
use App\Domains\Master\Filament\Resources\UserResource;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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
        $this->setFoundationAdminEnv();

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $branchUser = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($branchUser);

        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        app(\App\Domains\Platform\Support\CompanyContext::class)->set(null, null, null);
        $admin = User::query()->where('email', 'foundation@test.local')->firstOrFail();

        $this->assertNull($admin->company_id);
        $this->assertNull($admin->branch_id);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->hasRole('Direksi'));
        $this->assertSame(1, User::query()->where('email', 'foundation@test.local')->count());
    }

    public function test_foundation_admin_seeder_fails_explicitly_without_env(): void
    {
        $this->clearFoundationAdminEnv();

        try {
            $this->seed(\Database\Seeders\FoundationAdminSeeder::class);
            $this->fail('FoundationAdminSeeder seharusnya gagal bila env kosong.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('FOUNDATION_ADMIN_EMAIL', $e->getMessage());
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_foundation_admin_seeder_corrects_existing_user_with_wrong_company(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $this->setFoundationAdminEnv();

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $existing = User::factory()->create([
            'email' => 'foundation@test.local',
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'is_active' => false,
        ]);
        $existing->assignRole('K3');

        $this->seed(\Database\Seeders\FoundationAdminSeeder::class);

        $admin = $existing->fresh();
        $this->assertNull($admin->company_id);
        $this->assertNull($admin->branch_id);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->hasRole('Direksi'));
        $this->assertFalse($admin->hasRole('K3'));
        $this->assertTrue(Hash::check('secret-password', $admin->password));
        $this->assertSame(1, User::query()->where('email', 'foundation@test.local')->count());
    }

    public function test_within_scope_rejects_model_without_company_column_for_bound_user(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $bound = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);

        $checker = new class
        {
            use ChecksCompanyBranch;
        };

        $role = new Role(['name' => 'Direksi']);

        $this->assertFalse($checker->withinScope($bound, $role));
        $this->assertTrue($checker->withinScope($platform, $role));
    }

    public function test_role_policy_only_platform_actor_can_manage_roles(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $bound = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $bound->givePermissionTo('platform.roles.manage');

        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $platform->givePermissionTo('platform.roles.manage');

        $role = Role::query()->where('name', 'Direksi')->firstOrFail();

        $this->assertFalse($bound->can('viewAny', Role::class));
        $this->assertFalse($bound->can('create', Role::class));
        $this->assertFalse($bound->can('view', $role));
        $this->assertFalse($bound->can('update', $role));
        $this->assertFalse($bound->can('delete', $role));

        $this->assertTrue($platform->can('viewAny', Role::class));
        $this->assertTrue($platform->can('create', Role::class));
        $this->assertTrue($platform->can('view', $role));
        $this->assertTrue($platform->can('update', $role));
        $this->assertTrue($platform->can('delete', $role));
    }

    public function test_branch_manager_cannot_create_user_outside_scope_via_user_resource(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang A']);
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

        $managerA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $managerA->givePermissionTo('platform.users.manage');

        $this->actingAs($managerA);

        \Livewire\Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Lintas Company',
                'email' => 'lintas@test.local',
                'password' => 'password123',
                'company_id' => $otherCompany->id,
                'branch_id' => $otherBranch->id,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['company_id']);
        $this->assertDatabaseMissing('users', ['email' => 'lintas@test.local']);

        \Livewire\Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Platform',
                'email' => 'platform@test.local',
                'password' => 'password123',
                'company_id' => null,
                'branch_id' => null,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['company_id']);
        $this->assertDatabaseMissing('users', ['email' => 'platform@test.local']);

        $direksiRoleId = Role::query()->where('name', 'Direksi')->value('id');
        \Livewire\Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Eskalasi',
                'email' => 'eskalasi@test.local',
                'password' => 'password123',
                'company_id' => $company->id,
                'branch_id' => $branchA->id,
                'roles' => [$direksiRoleId],
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['roles.0']);
        $this->assertDatabaseMissing('users', ['email' => 'eskalasi@test.local']);

        $k3RoleId = Role::query()->where('name', 'K3')->value('id');
        \Livewire\Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Dalam Scope',
                'email' => 'dalam@test.local',
                'password' => 'password123',
                'company_id' => $company->id,
                'branch_id' => $branchA->id,
                'roles' => [$k3RoleId],
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::query()->where('email', 'dalam@test.local')->firstOrFail();
        $this->assertSame($company->id, (int) $created->company_id);
        $this->assertSame($branchA->id, (int) $created->branch_id);
        $this->assertTrue($created->hasRole('K3'));
    }

    public function test_user_resource_target_validation_rejects_direksi_and_inconsistent_branch(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

        $managerA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $direksiRoleId = Role::query()->where('name', 'Direksi')->value('id');

        try {
            UserResource::assertTargetWithinActorScope([
                'company_id' => $company->id,
                'branch_id' => $branchA->id,
                'roles' => [$direksiRoleId],
            ], $managerA);
            $this->fail('Validasi target seharusnya menolak peran Direksi untuk aktor terikat.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('data.roles', $e->errors());
        }

        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);

        try {
            UserResource::assertTargetWithinActorScope([
                'company_id' => $company->id,
                'branch_id' => $otherBranch->id,
                'roles' => [],
            ], $platform);
            $this->fail('Validasi target seharusnya menolak branch di luar company terpilih.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('data.branch_id', $e->errors());
        }
    }

    public function test_branch_manager_cannot_move_user_to_other_company_via_user_resource(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

        $managerA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $managerA->givePermissionTo('platform.users.manage');

        $target = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);

        $this->actingAs($managerA);

        \Livewire\Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->fillForm([
                'company_id' => $otherCompany->id,
                'branch_id' => $otherBranch->id,
            ])
            ->call('save')
            ->assertHasFormErrors(['company_id']);

        $this->assertSame($company->id, (int) $target->fresh()->company_id);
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

    private function setFoundationAdminEnv(string $email = 'foundation@test.local', string $password = 'secret-password'): void
    {
        putenv("FOUNDATION_ADMIN_EMAIL={$email}");
        putenv("FOUNDATION_ADMIN_PASSWORD={$password}");
        $_ENV['FOUNDATION_ADMIN_EMAIL'] = $email;
        $_ENV['FOUNDATION_ADMIN_PASSWORD'] = $password;
        $_SERVER['FOUNDATION_ADMIN_EMAIL'] = $email;
        $_SERVER['FOUNDATION_ADMIN_PASSWORD'] = $password;
    }

    private function clearFoundationAdminEnv(): void
    {
        putenv('FOUNDATION_ADMIN_EMAIL');
        putenv('FOUNDATION_ADMIN_PASSWORD');
        unset($_ENV['FOUNDATION_ADMIN_EMAIL'], $_ENV['FOUNDATION_ADMIN_PASSWORD']);
        unset($_SERVER['FOUNDATION_ADMIN_EMAIL'], $_SERVER['FOUNDATION_ADMIN_PASSWORD']);
    }
}
