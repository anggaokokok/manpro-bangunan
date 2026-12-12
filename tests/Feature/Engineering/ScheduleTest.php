<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleMilestone;
use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleTask;
use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleTaskDependency;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_task_derives_inclusive_calendar_duration_and_validates_dates(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);

        $task = $service->createTask($project->id, [
            'code' => 'A', 'name' => 'Pekerjaan A',
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
        ], $actor);
        $this->assertSame(10, $task->duration_days);

        $this->expectException(ValidationException::class);
        $service->createTask($project->id, [
            'code' => 'B', 'name' => 'Pekerjaan B',
            'planned_start_date' => '2026-01-10', 'planned_end_date' => '2026-01-01',
        ], $actor);
    }

    public function test_dependency_across_projects_or_to_self_is_rejected(): void
    {
        $company = Company::factory()->create();
        $projectA = Project::factory()->create(['company_id' => $company->id]);
        $projectB = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $taskA = $service->createTask($projectA->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $taskB = $service->createTask($projectB->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);

        try {
            $service->addDependency($taskB->id, $taskA->id, 'FS', 0, $actor);
            $this->fail('Dependensi lintas proyek harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_DEPENDENCY_CROSS_PROJECT', $e->getMessage());
        }

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_DEPENDENCY_SELF');
        $service->addDependency($taskA->id, $taskA->id, 'FS', 0, $actor);
    }

    public function test_milestone_is_a_plain_date_marker_on_project_or_task(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $task = $service->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10'], $actor);

        $milestone = $service->createMilestone($project->id, [
            'code' => 'PHO', 'name' => 'Serah terima sementara', 'planned_date' => '2026-01-10',
            'schedule_task_id' => $task->id,
        ], $actor);

        $this->assertSame('2026-01-10', $milestone->planned_date->format('Y-m-d'));
        $this->assertSame($task->id, $milestone->schedule_task_id);
    }

    public function test_filament_create_schedule_task_submit_persists_row_with_derived_duration(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo(['engineering.schedule-tasks.view', 'engineering.schedule-tasks.create']);
        $this->actingAs($actor);
        $this->get('/admin/schedule-tasks/create')->assertOk();

        Livewire::test(CreateScheduleTask::class)
            ->fillForm([
                'project_id' => $project->id,
                'code' => 'A', 'name' => 'Pekerjaan A',
                'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
                'status' => ScheduleTask::STATUS_PLANNED,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedule_tasks', [
            'company_id' => $company->id,
            'project_id' => $project->id,
            'code' => 'A',
            'duration_days' => 10,
            'status' => ScheduleTask::STATUS_PLANNED,
        ]);
        $this->assertSame(1, ScheduleTask::query()->count());
    }

    public function test_filament_create_schedule_milestone_submit_persists_marker(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $task = app(ScheduleService::class)->createTask($project->id, [
            'code' => 'A', 'name' => 'A',
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
        ], $actor);
        $actor->givePermissionTo(['engineering.schedule-milestones.view', 'engineering.schedule-milestones.create']);
        $this->actingAs($actor);
        $this->get('/admin/schedule-milestones/create')->assertOk();

        Livewire::test(CreateScheduleMilestone::class)
            ->fillForm([
                'project_id' => $project->id,
                'schedule_task_id' => $task->id,
                'code' => 'PHO', 'name' => 'Serah terima sementara',
                'planned_date' => '2026-01-10',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedule_milestones', [
            'company_id' => $company->id,
            'project_id' => $project->id,
            'schedule_task_id' => $task->id,
            'code' => 'PHO',
        ]);
        $this->assertSame(1, ScheduleMilestone::query()->count());
    }

    public function test_filament_create_schedule_dependency_submit_persists_fs_dependency(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $taskA = $service->createTask($project->id, [
            'code' => 'A', 'name' => 'A',
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
        ], $actor);
        $taskB = $service->createTask($project->id, [
            'code' => 'B', 'name' => 'B',
            'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10',
        ], $actor);
        $actor->givePermissionTo(['engineering.schedule-dependencies.view', 'engineering.schedule-dependencies.create']);
        $this->actingAs($actor);
        $this->get('/admin/schedule-task-dependencies/create')->assertOk();

        Livewire::test(CreateScheduleTaskDependency::class)
            ->fillForm([
                'successor_task_id' => $taskB->id,
                'predecessor_task_id' => $taskA->id,
                'type' => ScheduleTaskDependency::TYPE_FS,
                'lag_days' => 0,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedule_task_dependencies', [
            'company_id' => $company->id,
            'project_id' => $project->id,
            'predecessor_task_id' => $taskA->id,
            'successor_task_id' => $taskB->id,
            'type' => ScheduleTaskDependency::TYPE_FS,
            'lag_days' => 0,
        ]);
        $this->assertSame(1, ScheduleTaskDependency::query()->count());
    }

    public function test_update_task_recalculates_duration_and_cross_revision_dependency_is_rejected(): void
    {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $foreignActor = User::factory()->create(['company_id' => $otherCompany->id]);
        $service = app(ScheduleService::class);

        // Mutasi wajib scope strict: aktor company lain ditolak sebelum tulis.
        try {
            $service->createTask($project->id, [
                'code' => 'X', 'name' => 'X',
                'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
            ], $foreignActor);
            $this->fail('Task lintas-company harus ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame(0, ScheduleTask::query()->count());
        }

        $revisionA = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
        ]);
        $revisionB = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
        ]);
        $taskA = $service->createTask($project->id, [
            'code' => 'A', 'name' => 'A', 'rab_revision_id' => $revisionA->id,
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
        ], $actor);
        $taskB = $service->createTask($project->id, [
            'code' => 'B', 'name' => 'B', 'rab_revision_id' => $revisionB->id,
            'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10',
        ], $actor);

        $updated = $service->updateTask($taskA->id, ['planned_end_date' => '2026-01-20'], $actor);
        $this->assertSame(20, $updated->duration_days);

        try {
            $service->addDependency($taskB->id, $taskA->id, 'FS', 0, $actor);
            $this->fail('Dependensi lintas revisi harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_DEPENDENCY_CROSS_REVISION', $e->getMessage());
        }

        $this->assertSame(0, ScheduleTaskDependency::query()->count());
    }

    public function test_update_task_revision_change_after_dependency_created_is_rejected_and_stored_value_unchanged(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $revisionA = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
        ]);
        $revisionB = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
        ]);
        $taskA = $service->createTask($project->id, [
            'code' => 'A', 'name' => 'A', 'rab_revision_id' => $revisionA->id,
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
        ], $actor);
        $taskB = $service->createTask($project->id, [
            'code' => 'B', 'name' => 'B', 'rab_revision_id' => $revisionA->id,
            'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10',
        ], $actor);
        $service->addDependency($taskB->id, $taskA->id, 'FS', 0, $actor);

        // Task sebagai predecessor: ganti ke revisi B bentrok dengan
        // revisi ujung lain (task B pada revisi A).
        try {
            $service->updateTask($taskA->id, ['rab_revision_id' => $revisionB->id], $actor);
            $this->fail('Ganti revisi sesudah dependensi dibuat harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_DEPENDENCY_CROSS_REVISION', $e->getMessage());
        }
        $this->assertSame($revisionA->id, (int) $taskA->fresh()->rab_revision_id);

        // Task sebagai successor: perubahan ke null juga bentrok
        // (ujung lain ber-revisi terisi berbeda dari null).
        try {
            $service->updateTask($taskB->id, ['rab_revision_id' => null], $actor);
            $this->fail('Ganti revisi ke null sesudah dependensi dibuat harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_DEPENDENCY_CROSS_REVISION', $e->getMessage());
        }
        $this->assertSame($revisionA->id, (int) $taskB->fresh()->rab_revision_id);
    }

    public function test_update_task_revision_change_on_clean_task_succeeds(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $revisionA = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
        ]);
        $revisionB = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
        ]);
        $task = $service->createTask($project->id, [
            'code' => 'A', 'name' => 'A', 'rab_revision_id' => $revisionA->id,
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
        ], $actor);

        // Tanpa dependensi konflik dan tanpa alokasi: ganti revisi lolos.
        $updated = $service->updateTask($task->id, ['rab_revision_id' => $revisionB->id], $actor);
        $this->assertSame($revisionB->id, (int) $updated->fresh()->rab_revision_id);

        $cleared = $service->updateTask($task->id, ['rab_revision_id' => null], $actor);
        $this->assertNull($cleared->fresh()->rab_revision_id);
    }

    public function test_closed_project_rejects_schedule_mutations_and_nothing_changes(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $taskA = $service->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $taskB = $service->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10'], $actor);
        $taskC = $service->createTask($project->id, ['code' => 'C', 'name' => 'C', 'planned_start_date' => '2026-01-11', 'planned_end_date' => '2026-01-15'], $actor);
        $dependency = $service->addDependency($taskB->id, $taskA->id, 'FS', 0, $actor);

        $project->update(['status' => Project::STATUS_CLOSED]);

        $mutations = [
            'createTask' => fn (): mixed => $service->createTask($project->id, ['code' => 'D', 'name' => 'D', 'planned_start_date' => '2026-01-16', 'planned_end_date' => '2026-01-20'], $actor),
            'updateTask' => fn (): mixed => $service->updateTask($taskA->id, ['name' => 'A berubah'], $actor),
            'createMilestone' => fn (): mixed => $service->createMilestone($project->id, ['code' => 'PHO', 'name' => 'PHO', 'planned_date' => '2026-01-20'], $actor),
            'addDependency' => fn (): mixed => $service->addDependency($taskC->id, $taskB->id, 'FS', 0, $actor),
            'removeDependency' => fn () => $service->removeDependency($dependency->id, $actor),
        ];

        foreach ($mutations as $label => $mutation) {
            try {
                $mutation();
                $this->fail("Mutasi {$label} pada proyek Closed harus ditolak.");
            } catch (\DomainException $e) {
                $this->assertSame('PROJECT_CLOSED', $e->getMessage(), $label);
            }
        }

        $this->assertSame(3, ScheduleTask::query()->count());
        $this->assertSame('A', $taskA->fresh()->name);
        $this->assertSame(0, ScheduleMilestone::query()->count());
        $this->assertSame(1, ScheduleTaskDependency::query()->count());
    }

    public function test_dependency_type_and_lag_validation_allows_negative_lag(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $taskA = $service->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $taskB = $service->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10'], $actor);

        try {
            $service->addDependency($taskB->id, $taskA->id, 'XX', 0, $actor);
            $this->fail('Tipe dependensi di luar FS/SS/FF/SF harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }

        try {
            $service->addDependency($taskB->id, $taskA->id, 'FS', 1000, $actor);
            $this->fail('Lag di luar -999..999 harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lag_days', $e->errors());
        }

        $this->assertSame(0, ScheduleTaskDependency::query()->count());

        $dependency = $service->addDependency($taskB->id, $taskA->id, 'SS', -5, $actor);
        $this->assertSame(-5, $dependency->lag_days);
        $this->assertSame(ScheduleTaskDependency::TYPE_SS, $dependency->type);
    }

    public function test_archived_predecessor_is_rejected_and_remove_dependency_allows_readding(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ScheduleService::class);
        $taskA = $service->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $taskB = $service->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10'], $actor);
        $taskC = $service->createTask($project->id, ['code' => 'C', 'name' => 'C', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);

        $taskA->delete();

        // Penugasan baru anti-arsip: predecessor terarsip ditolak sebelum tulis.
        try {
            $service->addDependency($taskB->id, $taskA->id, 'FS', 0, $actor);
            $this->fail('Predecessor terarsip harus ditolak.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, ScheduleTaskDependency::query()->count());
        }

        $dependency = $service->addDependency($taskB->id, $taskC->id, 'FS', 0, $actor);
        $service->removeDependency($dependency->id, $actor);
        $this->assertSame(0, ScheduleTaskDependency::query()->count());

        $readded = $service->addDependency($taskB->id, $taskC->id, 'FS', 2, $actor);
        $this->assertSame(2, $readded->lag_days);
        $this->assertSame(1, ScheduleTaskDependency::query()->count());
    }
}
