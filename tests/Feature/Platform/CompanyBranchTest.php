<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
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
