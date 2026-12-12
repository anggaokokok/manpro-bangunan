<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Engineering\Services\CpmService;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CpmServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_forward_backward_pass_float_and_critical_path(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);

        $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10'], $actor);
        $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-11', 'planned_end_date' => '2026-01-20'], $actor);
        $c = $schedule->createTask($project->id, ['code' => 'C', 'name' => 'C', 'planned_start_date' => '2026-01-05', 'planned_end_date' => '2026-01-09'], $actor);
        $d = $schedule->createTask($project->id, ['code' => 'D', 'name' => 'D', 'planned_start_date' => '2026-01-21', 'planned_end_date' => '2026-01-25'], $actor);
        $schedule->addDependency($b->id, $a->id, 'FS', 0, $actor);
        $schedule->addDependency($c->id, $a->id, 'SS', 2, $actor);
        $schedule->addDependency($d->id, $b->id, 'FS', 0, $actor);
        $schedule->addDependency($d->id, $c->id, 'FF', 12, $actor);

        $result = app(CpmService::class)->calculate($project->id);
        $byCode = [];
        foreach ($result->tasks as $taskResult) {
            $byCode[$taskResult->code] = $taskResult;
        }

        // Forward: A 1-10 Jan; B mengikuti FS dari A; C tertahan tanggal rilis
        // 5 Jan (SS+2 dari A hanya menuntut 3 Jan); D dari FS B (=21 Jan) dan
        // FF dari C (EF_C 9 Jan + 12 = 21 Jan) -> 21-25 Jan.
        $this->assertSame('2026-01-01', $byCode['A']->earlyStart);
        $this->assertSame('2026-01-10', $byCode['A']->earlyFinish);
        $this->assertSame('2026-01-11', $byCode['B']->earlyStart);
        $this->assertSame('2026-01-20', $byCode['B']->earlyFinish);
        $this->assertSame('2026-01-05', $byCode['C']->earlyStart);
        $this->assertSame('2026-01-09', $byCode['C']->earlyFinish);
        $this->assertSame('2026-01-21', $byCode['D']->earlyStart);
        $this->assertSame('2026-01-25', $byCode['D']->earlyFinish);
        $this->assertSame('2026-01-25', $result->projectFinishDate);
        $this->assertSame(25, $result->totalDurationDays);

        // Backward: C mengambang 4 hari; A, B, D kritis.
        $this->assertSame(4, $byCode['C']->totalFloatDays);
        $this->assertFalse($byCode['C']->isCritical);
        $this->assertSame(0, $byCode['A']->totalFloatDays);
        $this->assertSame(0, $byCode['B']->totalFloatDays);
        $this->assertSame(0, $byCode['D']->totalFloatDays);
        $this->assertSame('2026-01-13', $byCode['C']->lateFinish);
        $this->assertSame([$a->id, $b->id, $d->id], $result->criticalPathTaskIds);
    }

    public function test_sf_dependency_drives_early_finish(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);

        $x = $schedule->createTask($project->id, ['code' => 'X', 'name' => 'X', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $y = $schedule->createTask($project->id, ['code' => 'Y', 'name' => 'Y', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-03'], $actor);
        $schedule->addDependency($y->id, $x->id, 'SF', 8, $actor);

        $result = app(CpmService::class)->calculate($project->id);
        $byCode = [];
        foreach ($result->tasks as $taskResult) {
            $byCode[$taskResult->code] = $taskResult;
        }

        // SF lag 8: EF_Y >= ES_X + 8 = 9 Jan -> ES_Y = 7 Jan (D_Y=3), EF_Y = 9 Jan.
        $this->assertSame('2026-01-07', $byCode['Y']->earlyStart);
        $this->assertSame('2026-01-09', $byCode['Y']->earlyFinish);
        $this->assertSame([$x->id, $y->id], $result->criticalPathTaskIds);
    }

    public function test_cycle_in_task_network_throws(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $a = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05']);
        $b = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10']);
        ScheduleTaskDependency::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'predecessor_task_id' => $a->id, 'successor_task_id' => $b->id, 'type' => 'FS', 'lag_days' => 0]);
        ScheduleTaskDependency::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'predecessor_task_id' => $b->id, 'successor_task_id' => $a->id, 'type' => 'FS', 'lag_days' => 0]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_CYCLE_DETECTED');
        app(CpmService::class)->calculate($project->id);
    }

    public function test_single_task_without_dependencies_is_critical_at_planned_dates(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $task = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-02-01', 'planned_end_date' => '2026-02-03']);

        $result = app(CpmService::class)->calculate($project->id);

        $this->assertSame('2026-02-01', $result->tasks[0]->earlyStart);
        $this->assertSame('2026-02-03', $result->tasks[0]->lateFinish);
        $this->assertSame(0, $result->tasks[0]->totalFloatDays);
        $this->assertSame([$task->id], $result->criticalPathTaskIds);
        $this->assertSame(3, $result->totalDurationDays);
    }

    public function test_no_tasks_throws_no_tasks_domain_exception(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);

        try {
            app(CpmService::class)->calculate($project->id);
            $this->fail('Proyek tanpa task harus ditolak SCHEDULE_NO_TASKS.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_NO_TASKS', $e->getMessage());
        }

        try {
            app(CpmService::class)->calculate($project->id, 999999);
            $this->fail('Filter revisi tanpa task harus ditolak SCHEDULE_NO_TASKS.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_NO_TASKS', $e->getMessage());
        }
    }

    public function test_revision_filter_calculates_only_tasks_in_revision(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);
        $revisionA = RabRevision::factory()->create(['company_id' => $company->id, 'project_id' => $project->id]);
        $revisionB = RabRevision::factory()->create(['company_id' => $company->id, 'project_id' => $project->id]);

        $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'rab_revision_id' => $revisionA->id, 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'rab_revision_id' => $revisionA->id, 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10'], $actor);
        $schedule->createTask($project->id, ['code' => 'C', 'name' => 'C', 'rab_revision_id' => $revisionB->id, 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-20'], $actor);
        $schedule->addDependency($b->id, $a->id, 'FS', 0, $actor);

        $filtered = app(CpmService::class)->calculate($project->id, $revisionA->id);

        $this->assertSame(['A', 'B'], array_map(fn ($taskResult): string => $taskResult->code, $filtered->tasks));
        $this->assertSame('2026-01-10', $filtered->projectFinishDate);
        $this->assertSame(10, $filtered->totalDurationDays);
        $this->assertSame([$a->id, $b->id], $filtered->criticalPathTaskIds);

        $unfiltered = app(CpmService::class)->calculate($project->id);

        $this->assertCount(3, $unfiltered->tasks);
        $this->assertSame('2026-01-20', $unfiltered->projectFinishDate);
    }

    public function test_cross_revision_dependency_in_project_wide_set_throws(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);
        $revisionA = RabRevision::factory()->create(['company_id' => $company->id, 'project_id' => $project->id]);
        $revisionB = RabRevision::factory()->create(['company_id' => $company->id, 'project_id' => $project->id]);

        $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10'], $actor);
        $schedule->addDependency($b->id, $a->id, 'FS', 0, $actor);

        // Keadaan korup historis: edge lama menjadi lintas-revisi
        // (pointer Task 7). Sejak fix wave final Paket C jalur
        // service updateTask menolak perubahan revisi yang bentrok
        // dengan dependensi yang ada, sehingga keadaan korup ini
        // disimulasikan langsung lewat query builder (setup) —
        // hitung level proyek wajib tetap fail-closed terhadap
        // data korup seperti itu, bukan diam-diam mengabaikan edge.
        $schedule->updateTask($a->id, ['rab_revision_id' => $revisionA->id], $actor);
        ScheduleTask::query()->whereKey($b->id)->update(['rab_revision_id' => $revisionB->id]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_DEPENDENCY_CROSS_REVISION');
        app(CpmService::class)->calculate($project->id);
    }

    public function test_cancelled_predecessor_is_excluded_and_successor_starts_at_its_release(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);

        $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10'], $actor);
        $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-08'], $actor);
        $schedule->addDependency($b->id, $a->id, 'FS', 0, $actor);
        $schedule->updateTask($a->id, ['status' => ScheduleTask::STATUS_CANCELLED], $actor);

        // Amendemen live-set: A Cancelled keluar dari node hitung
        // dan edge A->B diabaikan, sehingga B mulai dari rilisnya
        // sendiri (6 Jan), bukan tertahan FS dari A (11 Jan).
        $result = app(CpmService::class)->calculate($project->id);

        $this->assertSame(['B'], array_map(fn ($taskResult): string => $taskResult->code, $result->tasks));
        $this->assertSame('2026-01-06', $result->tasks[0]->earlyStart);
        $this->assertSame('2026-01-08', $result->tasks[0]->earlyFinish);
        $this->assertSame([$b->id], $result->criticalPathTaskIds);
        $this->assertSame('2026-01-08', $result->projectFinishDate);
        $this->assertSame(3, $result->totalDurationDays);
    }

    public function test_isolated_cancelled_task_does_not_poison_project_calculation(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $a = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'code' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05']);
        ScheduleTask::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'code' => 'B',
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-20',
            'status' => ScheduleTask::STATUS_CANCELLED,
        ]);

        // Task Cancelled terisolasi yang panjang tidak boleh
        // membatalkan CPM maupun memperpanjang tanggal selesai.
        $result = app(CpmService::class)->calculate($project->id);

        $this->assertSame(['A'], array_map(fn ($taskResult): string => $taskResult->code, $result->tasks));
        $this->assertSame([$a->id], $result->criticalPathTaskIds);
        $this->assertSame('2026-01-05', $result->projectFinishDate);
        $this->assertSame(5, $result->totalDurationDays);
    }

    public function test_project_with_only_cancelled_tasks_throws_no_tasks(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        ScheduleTask::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'code' => 'A',
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
            'status' => ScheduleTask::STATUS_CANCELLED,
        ]);

        // Himpunan hidup kosong = tanpa task untuk dihitung.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_NO_TASKS');
        app(CpmService::class)->calculate($project->id);
    }

    public function test_archived_predecessor_edge_is_ignored_and_successor_starts_at_its_release(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);

        $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-03'], $actor);
        $schedule->addDependency($b->id, $a->id, 'FS', 0, $actor);
        $a->delete();

        // Semantik live-set yang sama seperti Cancelled: task
        // terarsip di luar himpunan hidup sehingga edge-nya
        // diabaikan dan B mulai dari rilisnya sendiri (1 Jan),
        // bukan tertahan FS dari A (6 Jan).
        $result = app(CpmService::class)->calculate($project->id);

        $this->assertSame(['B'], array_map(fn ($taskResult): string => $taskResult->code, $result->tasks));
        $this->assertSame('2026-01-01', $result->tasks[0]->earlyStart);
        $this->assertSame('2026-01-03', $result->tasks[0]->earlyFinish);
        $this->assertSame([$b->id], $result->criticalPathTaskIds);
        $this->assertSame('2026-01-03', $result->projectFinishDate);
        $this->assertSame(3, $result->totalDurationDays);
    }

    public function test_negative_lag_fs_drives_forward_and_backward_pass(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);

        $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-03'], $actor);
        $schedule->addDependency($b->id, $a->id, 'FS', -3, $actor);

        $result = app(CpmService::class)->calculate($project->id);
        $byCode = [];
        foreach ($result->tasks as $taskResult) {
            $byCode[$taskResult->code] = $taskResult;
        }

        // FS lag -3: ES_B >= EF_A + 1 - 3 = 3 Jan -> B 3-5 Jan, keduanya kritis.
        $this->assertSame('2026-01-03', $byCode['B']->earlyStart);
        $this->assertSame('2026-01-05', $byCode['B']->earlyFinish);
        $this->assertSame(0, $byCode['A']->totalFloatDays);
        $this->assertSame(0, $byCode['B']->totalFloatDays);
        $this->assertSame([$a->id, $b->id], $result->criticalPathTaskIds);
        $this->assertSame('2026-01-05', $result->projectFinishDate);
        $this->assertSame(5, $result->totalDurationDays);
    }

    public function test_parallel_critical_tasks_sorted_by_early_start_then_code(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);

        // B1 dibuat lebih dulu (id lebih kecil) tetapi A2 harus lebih
        // dulu dalam hasil: urutan ES, lalu code, lalu id.
        $b1 = $schedule->createTask($project->id, ['code' => 'B1', 'name' => 'B1', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $a2 = $schedule->createTask($project->id, ['code' => 'A2', 'name' => 'A2', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05'], $actor);
        $schedule->createMilestone($project->id, ['code' => 'PHO', 'name' => 'Serah terima', 'planned_date' => '2026-01-05'], $actor);

        $result = app(CpmService::class)->calculate($project->id);

        // Milestone bukan node CPM: hanya dua task yang kembali, dan
        // kedua jalur kritis sejajar sama panjang sama-sama kritis.
        $this->assertSame(['A2', 'B1'], array_map(fn ($taskResult): string => $taskResult->code, $result->tasks));
        $this->assertSame([$a2->id, $b1->id], $result->criticalPathTaskIds);
        $this->assertSame(5, $result->totalDurationDays);
    }

    public function test_ss_backward_bound_can_drive_predecessor_float(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $schedule = app(ScheduleService::class);

        $a = $schedule->createTask($project->id, ['code' => 'A', 'name' => 'A', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10'], $actor);
        $b = $schedule->createTask($project->id, ['code' => 'B', 'name' => 'B', 'planned_start_date' => '2026-01-03', 'planned_end_date' => '2026-01-12'], $actor);
        $schedule->addDependency($b->id, $a->id, 'SS', 2, $actor);

        $result = app(CpmService::class)->calculate($project->id);
        $byCode = [];
        foreach ($result->tasks as $taskResult) {
            $byCode[$taskResult->code] = $taskResult;
        }

        // SS lag 2 mengikat kedua arah: ES_B = ES_A + 2 = 3 Jan dan
        // LF_A <= LS_B - 2 + D_A - 1 = 10 Jan, sehingga A kritis lewat
        // batas SS (bukan lewat LF_B mentah).
        $this->assertSame('2026-01-03', $byCode['B']->earlyStart);
        $this->assertSame('2026-01-10', $byCode['A']->lateFinish);
        $this->assertSame(0, $byCode['A']->totalFloatDays);
        $this->assertSame(0, $byCode['B']->totalFloatDays);
        $this->assertSame([$a->id, $b->id], $result->criticalPathTaskIds);
    }

    public function test_unknown_dependency_type_throws(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $a = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05']);
        $b = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-10']);
        ScheduleTaskDependency::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'predecessor_task_id' => $a->id, 'successor_task_id' => $b->id, 'type' => 'XX', 'lag_days' => 0]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_DEPENDENCY_TYPE_INVALID');
        app(CpmService::class)->calculate($project->id);
    }

    public function test_task_with_end_before_start_throws(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        ScheduleTask::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
            'planned_start_date' => '2026-01-10', 'planned_end_date' => '2026-01-01',
            'duration_days' => 10,
        ]);

        // Durasi diturunkan ulang dari tanggal; rentang terbalik
        // adalah data korup dan gagal sebelum hasil apa pun dihitung.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_TASK_INVALID_DATES');
        app(CpmService::class)->calculate($project->id);
    }
}
