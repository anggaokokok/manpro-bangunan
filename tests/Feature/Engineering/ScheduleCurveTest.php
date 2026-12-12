<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Filament\Resources\Pages\ListRabRevisions;
use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleCurvePoints;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleCurveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_curve_generation_produces_daily_linear_cumulative_reaching_100(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor); // 1-10 Jan, 10 hari -> 6/hari
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor); // 6-15 Jan, 10 hari -> 4/hari

        $points = $curve->generateForRevision($revision->id, $actor)->keyBy(fn ($p) => $p->curve_date->format('Y-m-d'));

        $this->assertCount(15, $points); // 2026-01-01 .. 2026-01-15 inklusif
        $this->assertSame('6.000000', bcadd($points['2026-01-01']->daily_weight_percent, '0', 6));
        $this->assertSame('6.000000', bcadd($points['2026-01-01']->cumulative_weight_percent, '0', 6));
        $this->assertSame('10.000000', bcadd($points['2026-01-06']->daily_weight_percent, '0', 6));
        $this->assertSame('30.000000', bcadd($points['2026-01-05']->cumulative_weight_percent, '0', 6));
        $this->assertSame('80.000000', bcadd($points['2026-01-10']->cumulative_weight_percent, '0', 6));
        $this->assertSame('4.000000', bcadd($points['2026-01-11']->daily_weight_percent, '0', 6));
        $this->assertSame('100.000000', bcadd($points['2026-01-15']->cumulative_weight_percent, '0', 6));
    }

    public function test_curve_generation_with_incomplete_allocation_is_rejected(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '30.0000', $actor); // kurang 10.0000 dari bobot item B

        try {
            $curve->generateForRevision($revision->id, $actor);
            $this->fail('Kurva-S dari alokasi belum lengkap harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_ALLOCATION_INCOMPLETE', $e->getMessage());
        }
        $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
    }

    public function test_curve_snapshot_rows_are_immutable_outside_regeneration(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $curve->generateForRevision($revision->id, $actor);
        $point = ScheduleCurvePoint::query()->orderBy('curve_date')->first();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Kurva-S rencana adalah snapshot');
        $point->update(['daily_weight_percent' => '99.000000']);
    }

    public function test_curve_point_cannot_be_deleted_directly(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $curve->generateForRevision($revision->id, $actor);
        $point = ScheduleCurvePoint::query()->orderBy('curve_date')->first();

        try {
            $point->delete();
            $this->fail('Baris kurva-S tidak boleh dihapus langsung di luar regenerasi.');
        } catch (\LogicException $e) {
            $this->assertSame('Kurva-S rencana adalah snapshot dan tidak dapat diubah atau dihapus secara langsung.', $e->getMessage());
        }
        $this->assertSame(15, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
    }

    public function test_curve_generation_requires_approved_revision(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks(approved: false);
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);

        try {
            $curve->generateForRevision($revision->id, $actor);
            $this->fail('Kurva-S dari revisi Draft harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('RAB_REVISION_NOT_APPROVED', $e->getMessage());
        }
        $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
    }

    public function test_curve_generation_with_cancelled_task_allocation_is_incomplete(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        // Task yang sudah teralokasi kemudian dibatalkan: bobotnya keluar
        // dari live-set Planned, sehingga kelengkapan alokasi gagal.
        $task1->update(['status' => ScheduleTask::STATUS_CANCELLED]);

        try {
            $curve->generateForRevision($revision->id, $actor);
            $this->fail('Kurva-S dengan alokasi pada task Cancelled harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('SCHEDULE_ALLOCATION_INCOMPLETE', $e->getMessage());
        }
        $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
    }

    public function test_curve_generation_requires_strict_scope(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $foreignActor = User::factory()->create(['company_id' => Company::factory()->create()->id]);

        try {
            $curve->generateForRevision($revision->id, $foreignActor);
            $this->fail('Generate kurva-S oleh aktor lintas-company harus ditolak.');
        } catch (AuthorizationException) {
            $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
        }
    }

    public function test_generate_curve_action_is_hidden_for_view_only_actor_and_curve_count_unchanged(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        // Aktor view-only dalam scope: tanpa permission generate,
        // aksi generate_curve tidak tersedia sama sekali.
        $actor->givePermissionTo(['engineering.rab-revisions.view', 'engineering.schedule-curves.view']);
        $this->actingAs($actor);

        Livewire::test(ListRabRevisions::class)
            ->assertTableActionHidden('generate_curve', $revision);

        $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
    }

    public function test_generate_curve_action_succeeds_for_actor_with_generate_permission(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $actor->givePermissionTo(['engineering.rab-revisions.view', 'engineering.schedule-curves.generate']);
        $this->actingAs($actor);

        Livewire::test(ListRabRevisions::class)
            ->assertTableActionVisible('generate_curve', $revision)
            ->callTableAction('generate_curve', $revision);

        $this->assertSame(15, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
    }

    public function test_curve_generation_truncation_residual_lands_on_last_row_and_gap_days_are_zero(): void
    {
        // Task 1: 60.0000 / 7 hari = 8.571428/hari (terpotong 6dp);
        // task 2 mulai 10 Jan sehingga 8-9 Jan adalah tanggal tanpa kontribusi.
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks(
            task1Start: '2026-01-01',
            task1End: '2026-01-07',
            task2Start: '2026-01-10',
            task2End: '2026-01-19',
        );
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);

        $points = $curve->generateForRevision($revision->id, $actor)->keyBy(fn ($p) => $p->curve_date->format('Y-m-d'));

        $this->assertCount(19, $points); // 2026-01-01 .. 2026-01-19 inklusif
        $this->assertSame('8.571428', bcadd($points['2026-01-01']->daily_weight_percent, '0', 6));
        $this->assertSame('59.999996', bcadd($points['2026-01-07']->cumulative_weight_percent, '0', 6));
        $this->assertSame('0.000000', bcadd($points['2026-01-08']->daily_weight_percent, '0', 6));
        $this->assertSame('59.999996', bcadd($points['2026-01-08']->cumulative_weight_percent, '0', 6));
        // Residual 0.000004 (100 - 99.999996) ditambahkan pada baris terakhir.
        $this->assertSame('4.000004', bcadd($points['2026-01-19']->daily_weight_percent, '0', 6));
        $this->assertSame('100.000000', bcadd($points['2026-01-19']->cumulative_weight_percent, '0', 6));
    }

    public function test_curve_generation_writes_single_audit_row_for_snapshot(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);

        $curve->generateForRevision($revision->id, $actor);
        // Regenerasi revisi yang sama menulis ulang snapshot-nya sendiri.
        $curve->generateForRevision($revision->id, $actor);

        $this->assertSame(15, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
        $audits = AuditLog::query()
            ->where('auditable_type', RabRevision::class)
            ->where('auditable_id', $revision->id)
            ->where('event', 'curve_generated')
            ->get();
        // Satu baris audit per generate, bukan satu per titik kurva.
        $this->assertCount(2, $audits);
        $this->assertSame($actor->id, $audits->first()->actor_id);
    }

    public function test_curve_regeneration_only_rewrites_own_revision_snapshot(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $curve->generateForRevision($revision->id, $actor);
        $originalPoints = ScheduleCurvePoint::query()
            ->where('rab_revision_id', $revision->id)
            ->orderBy('curve_date')
            ->get()
            ->map(fn (ScheduleCurvePoint $p): string => $p->curve_date->format('Y-m-d').'|'.bcadd($p->daily_weight_percent, '0', 6).'|'.bcadd($p->cumulative_weight_percent, '0', 6))
            ->all();

        // Revisi kedua disetujui penuh (revisi pertama menjadi Superseded);
        // generate revisi kedua tidak boleh menyentuh snapshot revisi pertama.
        $companyId = (int) $project->company_id;
        $pm = User::factory()->create(['company_id' => $companyId]);
        $pm->assignRole('Project Manager');
        $direksi = User::factory()->create(['company_id' => $companyId]);
        $direksi->assignRole('Direksi');
        $rab = app(RabRevisionService::class);
        $unit = Unit::query()->where('company_id', $companyId)->firstOrFail();
        $revision2 = $rab->createDraft($project->id, 'RAB kedua', $actor);
        $itemC = $rab->addItem($revision2->id, [
            'code' => 'C', 'name' => 'Item C', 'unit_id' => $unit->id,
            'volume' => '1.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $task3 = app(ScheduleService::class)->createTask($project->id, [
            'code' => 'T3', 'name' => 'T3', 'rab_revision_id' => $revision2->id,
            'planned_start_date' => '2026-02-01', 'planned_end_date' => '2026-02-05',
        ], $actor);
        $this->useCompanyContext($actor);
        $request = $rab->submitForApproval($revision2->id, $actor);
        app(ApprovalService::class)->approve($request->id, $pm->id);
        app(ApprovalService::class)->approve($request->id, $direksi->id, 'disetujui');
        $this->assertSame(RabRevision::STATUS_SUPERSEDED, $revision->fresh()->status);

        $curve->addAllocation($task3->id, $itemC->id, '100.0000', $actor);
        $curve->generateForRevision($revision2->id, $actor);

        $this->assertSame(5, ScheduleCurvePoint::query()->where('rab_revision_id', $revision2->id)->count());
        $untouched = ScheduleCurvePoint::query()
            ->where('rab_revision_id', $revision->id)
            ->orderBy('curve_date')
            ->get()
            ->map(fn (ScheduleCurvePoint $p): string => $p->curve_date->format('Y-m-d').'|'.bcadd($p->daily_weight_percent, '0', 6).'|'.bcadd($p->cumulative_weight_percent, '0', 6))
            ->all();
        $this->assertSame($originalPoints, $untouched);
    }

    public function test_curve_generation_on_closed_project_is_rejected_and_no_points_written(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $project->update(['status' => Project::STATUS_CLOSED]);

        try {
            $curve->generateForRevision($revision->id, $actor);
            $this->fail('Generate kurva-S pada proyek Closed harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());
    }

    public function test_list_schedule_curve_points_shows_generated_dates_and_cumulative(): void
    {
        [$project, $revision, $itemA, $itemB, $task1, $task2, $actor] = $this->approvedRabWithTwoTasks();
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $curve->generateForRevision($revision->id, $actor);
        $actor->givePermissionTo(['engineering.schedule-curves.view']);
        $this->actingAs($actor);

        Livewire::test(ListScheduleCurvePoints::class)
            ->assertSee('2026-01-01')
            ->assertSee('2026-01-15')
            ->assertSee('100.000000');
    }

    /**
     * Fixture: proyek IDR dengan revisi berisi item A (6x100000, bobot
     * 60.0000) dan item B (4x100000, bobot 40.0000) serta dua task pada
     * revisi yang sama. Revisi di-approve penuh lewat chain dua langkah
     * ApprovalService (PM lalu Direksi, pola RabApprovalTest) kecuali
     * $approved=false (revisi tetap Draft). Status tidak pernah dipalsukan.
     *
     * @return array{0: Project, 1: RabRevision, 2: RabItem, 3: RabItem, 4: ScheduleTask, 5: ScheduleTask, 6: User}
     */
    private function approvedRabWithTwoTasks(
        string $task1Start = '2026-01-01',
        string $task1End = '2026-01-10',
        string $task2Start = '2026-01-06',
        string $task2End = '2026-01-15',
        bool $approved = true,
    ): array {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $site = User::factory()->create(['company_id' => $company->id]);
        $site->assignRole('Pelaksanaan/Site');
        $pm = User::factory()->create(['company_id' => $company->id]);
        $pm->assignRole('Project Manager');
        $direksi = User::factory()->create(['company_id' => $company->id]);
        $direksi->assignRole('Direksi');
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB kurva-S', $site);
        $itemA = $rab->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);
        $itemB = $rab->addItem($revision->id, [
            'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);
        $this->assertSame('60.0000', bcadd($itemA->fresh()->weight_percent, '0', 4));
        $this->assertSame('40.0000', bcadd($itemB->fresh()->weight_percent, '0', 4));

        $schedule = app(ScheduleService::class);
        $task1 = $schedule->createTask($project->id, [
            'code' => 'T1', 'name' => 'T1', 'rab_revision_id' => $revision->id,
            'planned_start_date' => $task1Start, 'planned_end_date' => $task1End,
        ], $site);
        $task2 = $schedule->createTask($project->id, [
            'code' => 'T2', 'name' => 'T2', 'rab_revision_id' => $revision->id,
            'planned_start_date' => $task2Start, 'planned_end_date' => $task2End,
        ], $site);

        if ($approved) {
            $request = $rab->submitForApproval($revision->id, $site);
            app(ApprovalService::class)->approve($request->id, $pm->id);
            app(ApprovalService::class)->approve($request->id, $direksi->id, 'disetujui');
            $this->assertSame(RabRevision::STATUS_APPROVED, $revision->fresh()->status);
        }

        return [$project, $revision->fresh(), $itemA->fresh(), $itemB->fresh(), $task1, $task2, $site];
    }
}
