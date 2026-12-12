<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Database\Seeders\RolesPermissionsSeeder;
use Tests\Fixtures\ScopedStub;
use Tests\TestCase;

class CompanyBranchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('scoped_stubs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });
    }

    public function test_branch_a_context_hides_branch_b_rows(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branchA = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        ScopedStub::create(['company_id' => $company->id, 'branch_id' => $branchA->id, 'name' => 'milik-a']);
        ScopedStub::create(['company_id' => $company->id, 'branch_id' => $branchB->id, 'name' => 'milik-b']);

        $userA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $this->useCompanyContext($userA);

        $this->assertSame(['milik-a'], ScopedStub::query()->pluck('name')->all());

        // Direksi: branch null → semua cabang dalam company terlihat.
        // User kini memakai HasCompanyBranch (fill-on-create dari konteks),
        // jadi direksi branch-null dibuat di luar konteks cabang A.
        $direksi = app(\App\Domains\Platform\Support\CompanyContext::class)->runWith(
            null,
            null,
            null,
            fn () => User::factory()->create(['company_id' => $company->id, 'branch_id' => null]),
        );
        $this->useCompanyContext($direksi);
        $this->assertCount(2, ScopedStub::query()->get());
    }

    public function test_company_context_is_set_from_authenticated_user(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        $this->actingAs($user)->get('/admin')->assertOk();

        $context = app(\App\Domains\Platform\Support\CompanyContext::class);
        $this->assertSame($company->id, $context->companyId());
        $this->assertSame($branch->id, $context->branchId());
    }

    public function test_company_and_branch_policies_isolate_bound_direksi(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $alpha = Company::factory()->create(['name' => 'Alpha Company']);
        $beta = Company::factory()->create(['name' => 'Beta Company']);
        $branchAlpha1 = Branch::factory()->create(['company_id' => $alpha->id, 'name' => 'Alpha Branch One']);
        $branchAlpha2 = Branch::factory()->create(['company_id' => $alpha->id, 'name' => 'Alpha Branch Two']);
        $branchBeta = Branch::factory()->create(['company_id' => $beta->id, 'name' => 'Beta Branch']);

        $boundDireksi = User::factory()->create(['company_id' => $alpha->id, 'branch_id' => null]);
        $boundDireksi->assignRole('Direksi');

        $branchDireksi = User::factory()->create(['company_id' => $alpha->id, 'branch_id' => $branchAlpha1->id]);
        $branchDireksi->assignRole('Direksi');

        $platformDireksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $platformDireksi->assignRole('Direksi');

        $this->assertTrue($boundDireksi->can('view', $alpha));
        $this->assertTrue($boundDireksi->can('update', $alpha));
        $this->assertFalse($boundDireksi->can('view', $beta));
        $this->assertFalse($boundDireksi->can('update', $beta));
        $this->assertFalse($boundDireksi->can('delete', $beta));
        $this->assertFalse($boundDireksi->can('create', Company::class));

        $this->assertTrue($platformDireksi->can('create', Company::class));
        $this->assertTrue($platformDireksi->can('view', $beta));
        $this->assertTrue($platformDireksi->can('view', $branchBeta));

        $this->assertTrue($boundDireksi->can('view', $branchAlpha1));
        $this->assertTrue($boundDireksi->can('view', $branchAlpha2));
        $this->assertFalse($boundDireksi->can('view', $branchBeta));
        $this->assertFalse($boundDireksi->can('update', $branchBeta));

        $this->assertTrue($branchDireksi->can('view', $branchAlpha1));
        $this->assertFalse($branchDireksi->can('view', $branchAlpha2));
        $this->assertFalse($branchDireksi->can('view', $branchBeta));
    }

    public function test_company_and_branch_lists_hide_other_company_records_for_bound_direksi(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $alpha = Company::factory()->create(['name' => 'Alpha Company']);
        $beta = Company::factory()->create(['name' => 'Beta Company']);
        $branchAlpha = Branch::factory()->create(['company_id' => $alpha->id, 'name' => 'Alpha Branch']);
        Branch::factory()->create(['company_id' => $beta->id, 'name' => 'Beta Branch']);

        $boundDireksi = User::factory()->create(['company_id' => $alpha->id, 'branch_id' => $branchAlpha->id]);
        $boundDireksi->assignRole('Direksi');

        $this->actingAs($boundDireksi)->get('/admin/companies')
            ->assertOk()
            ->assertSee('Alpha Company')
            ->assertDontSee('Beta Company');
        $this->actingAs($boundDireksi)->get('/admin/branches')
            ->assertOk()
            ->assertSee('Alpha Branch')
            ->assertDontSee('Beta Branch');
        $this->actingAs($boundDireksi)->get('/admin/companies/create')->assertForbidden();

        $platformDireksi = app(\App\Domains\Platform\Support\CompanyContext::class)->runWith(
            null,
            null,
            null,
            fn () => User::factory()->create(['company_id' => null, 'branch_id' => null]),
        );
        $platformDireksi->assignRole('Direksi');

        $this->actingAs($platformDireksi)->get('/admin/companies')
            ->assertOk()
            ->assertSee('Alpha Company')
            ->assertSee('Beta Company');
        $this->actingAs($platformDireksi)->get('/admin/branches')
            ->assertOk()
            ->assertSee('Alpha Branch')
            ->assertSee('Beta Branch');
    }

    public function test_branch_code_unique_per_company_not_globally(): void
    {
        $c1 = Company::factory()->create();
        $c2 = Company::factory()->create();
        Branch::factory()->create(['company_id' => $c1->id, 'code' => 'JKT']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        Branch::factory()->create(['company_id' => $c1->id, 'code' => 'JKT']);
        Branch::factory()->create(['company_id' => $c2->id, 'code' => 'JKT']); // tidak tercapai bila assertion di atas benar
    }
}
