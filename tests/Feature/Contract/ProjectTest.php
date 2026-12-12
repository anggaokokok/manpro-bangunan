<?php
namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\Pages\CreateProject;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_create_project_submit_persists_row_with_actor_scope(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $pm = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['contract.projects.view', 'contract.projects.create']);
        $this->actingAs($actor);
        $this->get('/admin/projects/create')->assertOk();

        Livewire::test(CreateProject::class)
            ->fillForm([
                'code' => 'PRJ001', 'name' => 'Gedung Contoh',
                'client_id' => $client->id, 'project_manager_id' => $pm->id,
                'currency_code' => 'IDR', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
                'estimated_value' => '1250000000.00', 'status' => 'Draft',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('projects', [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ001', 'currency_code' => 'IDR', 'status' => 'Draft',
        ]);
    }

    public function test_project_code_duplicate_same_company_via_form_is_validation_error_not_500(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo(['contract.projects.view', 'contract.projects.create']);
        $this->actingAs($actor);
        $this->get('/admin/projects/create')->assertOk();

        Livewire::test(CreateProject::class)
            ->fillForm(['code' => 'PRJ001', 'name' => 'Duplikat', 'status' => 'Draft'])
            ->call('create')
            ->assertHasFormErrors(['code']);

        $this->assertSame(1, Project::query()->where('code', 'PRJ001')->count());
    }

    public function test_numbering_and_period_keys_come_from_same_project_entity(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
        ]);
        $period = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'year' => 2026, 'month' => 1, 'status' => 'Open',
        ]);

        // numbering: kunci proyek = KODE proyek dari entitas yang sama
        $number = app(DocumentNumberService::class)->next(
            $company->id, $branch->id, $project->code, 'contract', null, new \DateTimeImmutable('2026-01-15'),
        );
        $this->assertSame('KNS-JKT-PRJ001-CONTRACT-2026-000001', $number);
        $this->assertSame('PRJ001', IssuedDocumentNumber::query()->where('number', $number)->first()->project_key);

        // periode: kunci proyek = (string) id proyek dari entitas yang sama
        $this->assertSame((string) $project->id, ProjectPeriod::projectKeyFor((int) $project->id));
        $found = app(PeriodLockService::class)->ensureOpen(
            $company->id, $branch->id, (int) $project->id, new \DateTimeImmutable('2026-01-20'),
        );
        $this->assertSame($period->id, $found->id);
    }

    public function test_closed_project_rejects_update_and_branch_bound_actor_reads_but_cannot_decide_company_level_project(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $companyLevel = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'status' => 'Active',
        ]);
        $actorA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchA->id]);
        $actorA->givePermissionTo(['contract.projects.view', 'contract.projects.update', 'contract.projects.close']);

        // Baca lenient: terlihat; putus strict: tidak.
        $this->assertTrue($actorA->can('view', $companyLevel));
        $this->assertFalse($actorA->can('update', $companyLevel));
        $this->assertFalse($actorA->can('close', $companyLevel));

        $this->useCompanyContext($actorA);
        $service = app(\App\Domains\Contract\Services\ProjectService::class);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->close($companyLevel->id, $actorA);

        $closed = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branchA->id, 'status' => 'Closed',
        ]);
        try {
            $service->update($closed->id, ['name' => 'Baru'], $actorA);
            $this->fail('Update proyek Closed harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
    }

    public function test_create_with_cross_company_project_manager_is_rejected(): void
    {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $foreignPm = User::factory()->create(['company_id' => $otherCompany->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('PROJECT_MANAGER_OUT_OF_SCOPE');
        app(\App\Domains\Contract\Services\ProjectService::class)->create([
            'company_id' => $company->id, 'code' => 'PRJ009', 'name' => 'X',
            'client_id' => $client->id, 'project_manager_id' => $foreignPm->id,
            'currency_code' => 'IDR', 'status' => 'Draft',
        ], $actor);
    }

    public function test_create_with_archived_client_is_rejected(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $client->delete();
        $pm = User::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        try {
            app(\App\Domains\Contract\Services\ProjectService::class)->create([
                'company_id' => $company->id, 'code' => 'PRJARC', 'name' => 'Arsip',
                'client_id' => $client->id, 'project_manager_id' => $pm->id,
                'currency_code' => 'IDR', 'status' => 'Draft',
            ], $actor);
            $this->fail('Create proyek dengan client terarsip harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_CLIENT_OUT_OF_SCOPE', $e->getMessage());
        }

        $this->assertSame(0, Project::query()->count());
    }

    public function test_create_with_inactive_project_manager_is_rejected(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $inactivePm = User::factory()->create(['company_id' => $company->id, 'is_active' => false]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        try {
            app(\App\Domains\Contract\Services\ProjectService::class)->create([
                'company_id' => $company->id, 'code' => 'PRJINA', 'name' => 'Nonaktif',
                'client_id' => $client->id, 'project_manager_id' => $inactivePm->id,
                'currency_code' => 'IDR', 'status' => 'Draft',
            ], $actor);
            $this->fail('Create proyek dengan PM nonaktif harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_MANAGER_OUT_OF_SCOPE', $e->getMessage());
        }

        $this->assertSame(0, Project::query()->count());
    }

    public function test_update_without_changing_client_or_pm_succeeds_after_they_become_unavailable(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $pm = User::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(\App\Domains\Contract\Services\ProjectService::class);
        $project = $service->create([
            'company_id' => $company->id, 'code' => 'PRJHIS', 'name' => 'Historis',
            'client_id' => $client->id, 'project_manager_id' => $pm->id,
            'currency_code' => 'IDR', 'status' => 'Draft',
        ], $actor);

        $client->delete();
        $pm->update(['is_active' => false]);

        $updated = $service->update($project->id, [
            'name' => 'Historis Diubah',
            'client_id' => $client->id,
            'project_manager_id' => $pm->id,
        ], $actor);

        $this->assertSame('Historis Diubah', $updated->fresh()->name);
        $this->assertSame($client->id, $updated->fresh()->client_id);
        $this->assertSame($pm->id, $updated->fresh()->project_manager_id);
    }
}
