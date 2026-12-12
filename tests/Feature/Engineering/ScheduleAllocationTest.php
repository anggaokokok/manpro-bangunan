<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleTaskRabAllocation;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_allocation_exceeding_item_weight_is_rejected(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB alokasi', $actor);
        $itemA = $rab->addItem($revision->id, [
            'code' => 'A', 'name' => 'A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $itemB = $rab->addItem($revision->id, [
            'code' => 'B', 'name' => 'B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $this->assertSame('60.0000', bcadd($itemA->fresh()->weight_percent, '0', 4));
        $this->assertSame('40.0000', bcadd($itemB->fresh()->weight_percent, '0', 4));

        $schedule = app(ScheduleService::class);
        $task1 = $schedule->createTask($project->id, [
            'code' => 'T1', 'name' => 'T1', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
            'rab_revision_id' => $revision->id,
        ], $actor);
        $task2 = $schedule->createTask($project->id, [
            'code' => 'T2', 'name' => 'T2', 'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-15',
            'rab_revision_id' => $revision->id,
        ], $actor);

        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $this->assertSame('60.0000', $curve->allocatedWeightForItem($itemA->id));

        // Item B berbobot persis 40.0000: alokasi tambahan 0.0001 apa pun harus ditolak.
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT');
        $curve->addAllocation($task1->id, $itemB->id, '0.0001', $actor);
    }

    public function test_allocation_across_revisions_is_rejected(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $rab = app(RabRevisionService::class);
        $revision1 = $rab->createDraft($project->id, 'Rev 1', $actor);
        $item = $rab->addItem($revision1->id, [
            'code' => 'A', 'name' => 'A', 'unit_id' => $unit->id,
            'volume' => '1.0000', 'unit_price' => '100.00', 'currency_code' => 'IDR',
        ], $actor);
        $revision2 = $rab->createDraft($project->id, 'Rev 2', $actor);
        $task = app(ScheduleService::class)->createTask($project->id, [
            'code' => 'T', 'name' => 'T', 'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-05',
            'rab_revision_id' => $revision2->id,
        ], $actor);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_ALLOCATION_CROSS_REVISION');
        app(ScheduleCurveService::class)->addAllocation($task->id, $item->id, '10.0000', $actor);
    }

    public function test_allocation_to_task_without_revision_is_rejected(): void
    {
        [$actor, $item, $task] = $this->allocationFixture(withTaskRevision: false);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('SCHEDULE_ALLOCATION_CROSS_REVISION');
        app(ScheduleCurveService::class)->addAllocation($task->id, $item->id, '10.0000', $actor);
    }

    public function test_duplicate_allocation_pair_is_rejected_before_write(): void
    {
        [$actor, $item, $task] = $this->allocationFixture();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task->id, $item->id, '10.0000', $actor);

        try {
            $curve->addAllocation($task->id, $item->id, '10.0000', $actor);
            $this->fail('Pasangan alokasi duplikat harus ditolak di service sebelum tulis.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rab_item_id', $e->errors());
        }

        $this->assertSame(1, ScheduleTaskRabAllocation::query()->count());
        $this->assertSame('10.0000', $curve->allocatedWeightForItem($item->id));
    }

    public function test_update_allocation_excludes_itself_from_item_total(): void
    {
        [$actor, $item, $task, $task2] = $this->allocationFixture(secondTask: true);
        $curve = app(ScheduleCurveService::class);
        $first = $curve->addAllocation($task->id, $item->id, '90.0000', $actor);
        $curve->addAllocation($task2->id, $item->id, '10.0000', $actor);

        // Total item 100.0000: menulis ulang bobot sendiri 90.0000 tetap lolos
        // hanya bila baris itu sendiri dikecualikan dari hitungan.
        $updated = $curve->updateAllocation($first->id, '90.0000', $actor);
        $this->assertSame('90.0000', bcadd((string) $updated->allocated_weight_percent, '0', 4));

        try {
            $curve->updateAllocation($first->id, '90.0001', $actor);
            $this->fail('Ubah bobot yang melampaui total item harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT', $e->getMessage());
        }

        $this->assertSame('90.0000', bcadd((string) $first->fresh()->allocated_weight_percent, '0', 4));
        $this->assertSame('100.0000', $curve->allocatedWeightForItem($item->id));
    }

    public function test_allocation_to_cancelled_task_is_rejected_fail_closed(): void
    {
        [$actor, $item, $task] = $this->allocationFixture();
        $task->update(['status' => ScheduleTask::STATUS_CANCELLED]);

        try {
            app(ScheduleCurveService::class)->addAllocation($task->id, $item->id, '10.0000', $actor);
            $this->fail('Alokasi ke task Cancelled harus ditolak (live-set kurva-S hanya Planned).');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_ALLOCATION_TASK_CANCELLED', $e->getMessage());
        }

        $this->assertSame(0, ScheduleTaskRabAllocation::query()->count());
    }

    public function test_archived_task_or_item_cannot_be_new_allocation_target(): void
    {
        [$actor, $item, $task, $task2] = $this->allocationFixture(secondTask: true);
        $curve = app(ScheduleCurveService::class);

        $item->delete();

        try {
            $curve->addAllocation($task->id, $item->id, '10.0000', $actor);
            $this->fail('Item terarsip tidak boleh menjadi target alokasi baru.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, ScheduleTaskRabAllocation::query()->count());
        }

        $item->restore();
        $task->delete();

        try {
            $curve->addAllocation($task->id, $item->id, '10.0000', $actor);
            $this->fail('Task terarsip tidak boleh menjadi target alokasi baru.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, ScheduleTaskRabAllocation::query()->count());
        }

        $this->assertNotNull($task2->fresh());
    }

    public function test_allocation_mutations_require_strict_scope_and_positive_weight(): void
    {
        [$actor, $item, $task] = $this->allocationFixture();
        $foreignActor = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $curve = app(ScheduleCurveService::class);

        try {
            $curve->addAllocation($task->id, $item->id, '10.0000', $foreignActor);
            $this->fail('Aktor lintas-company harus ditolak sebelum tulis.');
        } catch (AuthorizationException) {
            $this->assertSame(0, ScheduleTaskRabAllocation::query()->count());
        }

        try {
            $curve->addAllocation($task->id, $item->id, '0.0000', $actor);
            $this->fail('Bobot alokasi nol harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('allocated_weight_percent', $e->errors());
        }

        try {
            $curve->addAllocation($task->id, $item->id, '1e2', $actor);
            $this->fail('Bobot alokasi notasi saintifik harus ditolak sebagai validation, bukan error bcmath.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('allocated_weight_percent', $e->errors());
        }

        $this->assertSame(0, ScheduleTaskRabAllocation::query()->count());
        $this->assertSame('0.0000', $curve->allocatedWeightForItem($item->id));
    }

    public function test_remove_allocation_allows_readding_same_pair(): void
    {
        [$actor, $item, $task] = $this->allocationFixture();
        $curve = app(ScheduleCurveService::class);
        $allocation = $curve->addAllocation($task->id, $item->id, '10.0000', $actor);

        $curve->removeAllocation($allocation->id, $actor);

        $this->assertSame(0, ScheduleTaskRabAllocation::query()->count());
        $this->assertSame('0.0000', $curve->allocatedWeightForItem($item->id));

        $readded = $curve->addAllocation($task->id, $item->id, '20.0000', $actor);
        $this->assertSame('20.0000', bcadd((string) $readded->allocated_weight_percent, '0', 4));
        $this->assertSame(1, ScheduleTaskRabAllocation::query()->count());
    }

    public function test_update_task_revision_change_after_allocation_created_is_rejected(): void
    {
        [$actor, $item, $task] = $this->allocationFixture();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task->id, $item->id, '10.0000', $actor);
        $revisionB = app(RabRevisionService::class)->createDraft((int) $task->project_id, 'Revisi B', $actor);
        $schedule = app(ScheduleService::class);

        try {
            $schedule->updateTask($task->id, ['rab_revision_id' => $revisionB->id], $actor);
            $this->fail('Ganti revisi sesudah alokasi dibuat harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_ALLOCATION_CROSS_REVISION', $e->getMessage());
        }
        $this->assertSame((int) $item->rab_revision_id, (int) $task->fresh()->rab_revision_id);

        // Ke null pun perubahan efektif dan sama-sama ditolak.
        try {
            $schedule->updateTask($task->id, ['rab_revision_id' => null], $actor);
            $this->fail('Ganti revisi ke null sesudah alokasi dibuat harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_ALLOCATION_CROSS_REVISION', $e->getMessage());
        }
        $this->assertSame((int) $item->rab_revision_id, (int) $task->fresh()->rab_revision_id);
        $this->assertSame('10.0000', $curve->allocatedWeightForItem($item->id));
    }

    public function test_closed_project_rejects_allocation_mutations_and_nothing_changes(): void
    {
        [$actor, $item, $task, $task2] = $this->allocationFixture(secondTask: true);
        $curve = app(ScheduleCurveService::class);
        $allocation = $curve->addAllocation($task->id, $item->id, '10.0000', $actor);
        Project::query()->whereKey($task->project_id)->update(['status' => Project::STATUS_CLOSED]);

        $mutations = [
            'addAllocation' => fn (): mixed => $curve->addAllocation($task2->id, $item->id, '10.0000', $actor),
            'updateAllocation' => fn (): mixed => $curve->updateAllocation($allocation->id, '20.0000', $actor),
            'removeAllocation' => fn () => $curve->removeAllocation($allocation->id, $actor),
        ];

        foreach ($mutations as $label => $mutation) {
            try {
                $mutation();
                $this->fail("Mutasi {$label} pada proyek Closed harus ditolak.");
            } catch (\DomainException $e) {
                $this->assertSame('PROJECT_CLOSED', $e->getMessage(), $label);
            }
        }

        $this->assertSame(1, ScheduleTaskRabAllocation::query()->count());
        $this->assertSame('10.0000', bcadd((string) $allocation->fresh()->allocated_weight_percent, '0', 4));
    }

    public function test_filament_create_allocation_submit_persists_row_via_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$actor, $item, $task] = $this->allocationFixture();
        $actor->givePermissionTo(['engineering.schedule-allocations.view', 'engineering.schedule-allocations.create']);
        $this->actingAs($actor);
        $this->get('/admin/schedule-task-rab-allocations/create')->assertOk();

        Livewire::test(CreateScheduleTaskRabAllocation::class)
            ->fillForm([
                'schedule_task_id' => $task->id,
                'rab_item_id' => $item->id,
                'allocated_weight_percent' => '25.0000',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedule_task_rab_allocations', [
            'company_id' => $task->company_id,
            'project_id' => $task->project_id,
            'schedule_task_id' => $task->id,
            'rab_item_id' => $item->id,
            'allocated_weight_percent' => '25.0000',
        ]);
        $this->assertSame(1, ScheduleTaskRabAllocation::query()->count());
    }

    /**
     * Fixture satu proyek: revisi Draft berisi satu item berbobot 100.0000
     * (vol 1 x harga 100, satu-satunya item) dan task Planned pada revisi
     * yang sama (opsional task kedua / task tanpa revisi).
     *
     * @return array{0: User, 1: RabItem, 2: ScheduleTask, 3?: ScheduleTask}
     */
    private function allocationFixture(bool $secondTask = false, bool $withTaskRevision = true): array
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB fixture', $actor);
        $item = $rab->addItem($revision->id, [
            'code' => 'A', 'name' => 'A', 'unit_id' => $unit->id,
            'volume' => '1.0000', 'unit_price' => '100.00', 'currency_code' => 'IDR',
        ], $actor);
        $this->assertSame('100.0000', bcadd($item->fresh()->weight_percent, '0', 4));

        $schedule = app(ScheduleService::class);
        $taskData = [
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
        ];

        if ($withTaskRevision) {
            $taskData['rab_revision_id'] = $revision->id;
        }

        $task = $schedule->createTask($project->id, [
            'code' => 'T1', 'name' => 'T1', ...$taskData,
        ], $actor);

        if (! $secondTask) {
            return [$actor, $item, $task];
        }

        $task2 = $schedule->createTask($project->id, [
            'code' => 'T2', 'name' => 'T2', 'rab_revision_id' => $revision->id,
            'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-15',
        ], $actor);

        return [$actor, $item, $task, $task2];
    }
}
