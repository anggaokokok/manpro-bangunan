<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Filament\Resources\Pages\CreateDailyReport;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class DailyReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_persists_daily_report_with_manpower_and_equipment(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $subcon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $equipment = Equipment::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        $report = app(DailyReportService::class)->create([
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
            'weather' => 'Hujan ringan',
            'manpower_entries' => [
                ['worker_id' => $worker->id],
                ['subcontractor_id' => $subcon->id, 'headcount' => 6, 'trade' => 'Bekisting'],
            ],
            'equipment_entries' => [['equipment_id' => $equipment->id, 'operating_hours' => '7.50']],
        ], $actor);

        $this->assertSame('Draft', $report->status);
        $this->assertSame(2, $report->manpowerEntries()->count());
        $this->assertSame(1, $report->manpowerEntries()->whereNotNull('worker_id')->first()->headcount);
        $this->assertSame('7.50', $report->equipmentEntries()->first()->operating_hours);
    }

    public function test_second_report_on_same_project_date_is_rejected(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(DailyReportService::class);

        $first = $service->create([
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
        ], $actor);
        $second = $service->create([
            'project_id' => $project->id,
            'report_date' => '2026-03-06',
        ], $actor);

        // Create kedua pada (project_id, report_date) yang sama ditolak.
        try {
            $service->create([
                'project_id' => $project->id,
                'report_date' => '2026-03-05',
            ], $actor);
            $this->fail('Create laporan kedua pada tanggal sama harus DAILY_REPORT_DUPLICATE_DATE.');
        } catch (DomainException $e) {
            $this->assertSame('DAILY_REPORT_DUPLICATE_DATE', $e->getMessage());
        }

        // updateDraft yang memindahkan tanggal menabrak laporan lain ditolak.
        try {
            $service->updateDraft($second->id, [
                'report_date' => '2026-03-05',
            ], $actor);
            $this->fail('updateDraft yang menabrak tanggal laporan lain harus DAILY_REPORT_DUPLICATE_DATE.');
        } catch (DomainException $e) {
            $this->assertSame('DAILY_REPORT_DUPLICATE_DATE', $e->getMessage());
        }

        $this->assertSame('2026-03-06', $second->fresh()->report_date->format('Y-m-d'));
        $this->assertSame(2, DailyReport::query()->count());
    }

    public function test_submit_requires_open_period_and_freezes_report(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(DailyReportService::class);

        $report = $service->create([
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
        ], $actor);

        // Tanpa periode terdefinisi untuk report_date -> PERIOD_NOT_DEFINED,
        // status tidak berubah.
        try {
            $service->submit($report->id, $actor);
            $this->fail('Submit tanpa periode terdefinisi harus PERIOD_NOT_DEFINED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_NOT_DEFINED', $e->getMessage());
        }
        $this->assertSame('Draft', $report->fresh()->status);

        // Periode Closed -> PERIOD_CLOSED sebelum status berubah.
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_CLOSED,
        ]);
        try {
            $service->submit($report->id, $actor);
            $this->fail('Submit pada periode Closed harus PERIOD_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PERIOD_CLOSED', $e->getMessage());
        }
        $this->assertSame('Draft', $report->fresh()->status);
        $this->assertNull($report->fresh()->submitted_at);

        // Periode Open -> submit sukses, tepat satu audit submitted.
        ProjectPeriod::query()->delete();
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);
        $service->submit($report->id, $actor);
        $fresh = $report->fresh();
        $this->assertSame('Submitted', $fresh->status);
        $this->assertNotNull($fresh->submitted_at);
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DailyReport::class)
            ->where('auditable_id', $report->id)
            ->where('event', 'submitted')
            ->count());

        // Isi laporan beku sesudah Submitted.
        try {
            $service->updateDraft($report->id, [
                'report_date' => '2026-03-07',
                'weather' => 'Cerah',
            ], $actor);
            $this->fail('updateDraft sesudah Submitted harus DAILY_REPORT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('DAILY_REPORT_NOT_DRAFT', $e->getMessage());
        }
        $this->assertSame('2026-03-05', $report->fresh()->report_date->format('Y-m-d'));

        // Submit kedua juga ditolak.
        try {
            $service->submit($report->id, $actor);
            $this->fail('Submit kedua harus DAILY_REPORT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('DAILY_REPORT_NOT_DRAFT', $e->getMessage());
        }
    }

    public function test_manpower_requires_exactly_one_usable_source(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $subcon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $inactiveWorker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => false]);
        $archivedWorker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $archivedWorker->delete();
        $inactiveSubcon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => false]);
        $this->useCompanyContext($actor);
        $service = app(DailyReportService::class);

        $attempt = function (array $manpower) use ($service, $project, $actor): void {
            $service->create([
                'project_id' => $project->id,
                'report_date' => '2026-03-05',
                'manpower_entries' => $manpower,
            ], $actor);
        };

        // Worker dan subkon sekaligus terisi -> tepat satu sumber wajib.
        try {
            $attempt([['worker_id' => $worker->id, 'subcontractor_id' => $subcon->id, 'headcount' => 1]]);
            $this->fail('Baris dengan worker dan subkon sekaligus harus ValidationException manpower_entries.0.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('manpower_entries.0', $e->errors());
        }

        // Keduanya kosong -> tepat satu sumber wajib.
        try {
            $attempt([['headcount' => 1]]);
            $this->fail('Baris tanpa sumber harus ValidationException manpower_entries.0.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('manpower_entries.0', $e->errors());
        }

        // Worker nonaktif / terarsip tidak usable.
        foreach ([$inactiveWorker, $archivedWorker] as $unusableWorker) {
            try {
                $attempt([['worker_id' => $unusableWorker->id]]);
                $this->fail('Worker nonaktif/terarsip harus MANPOWER_WORKER_NOT_USABLE.');
            } catch (DomainException $e) {
                $this->assertSame('MANPOWER_WORKER_NOT_USABLE', $e->getMessage());
            }
        }

        // Subkon nonaktif tidak usable.
        try {
            $attempt([['subcontractor_id' => $inactiveSubcon->id, 'headcount' => 2]]);
            $this->fail('Subkon nonaktif harus MANPOWER_SUBCONTRACTOR_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('MANPOWER_SUBCONTRACTOR_NOT_USABLE', $e->getMessage());
        }

        // Headcount subkon 0 tidak valid.
        try {
            $attempt([['subcontractor_id' => $subcon->id, 'headcount' => 0]]);
            $this->fail('Headcount subkon 0 harus ValidationException manpower_entries.0.headcount.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('manpower_entries.0.headcount', $e->errors());
        }

        // Headcount worker selain 1 tidak valid (dipaksa 1).
        try {
            $attempt([['worker_id' => $worker->id, 'headcount' => 2]]);
            $this->fail('Headcount worker 2 harus ValidationException manpower_entries.0.headcount.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('manpower_entries.0.headcount', $e->errors());
        }

        // Worker yang sama dua kali dalam satu laporan ditolak.
        try {
            $attempt([['worker_id' => $worker->id], ['worker_id' => $worker->id]]);
            $this->fail('Worker ganda harus MANPOWER_DUPLICATE_WORKER.');
        } catch (DomainException $e) {
            $this->assertSame('MANPOWER_DUPLICATE_WORKER', $e->getMessage());
        }

        // Semua penolakan tanpa menulis apa pun.
        $this->assertSame(0, DailyReport::query()->count());
    }

    public function test_equipment_hours_are_strict_decimal_within_a_day(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $equipment = Equipment::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $inactiveEquipment = Equipment::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => false]);
        $this->useCompanyContext($actor);
        $service = app(DailyReportService::class);

        // Eksponen, di luar satu hari, nol, dan >2 digit desimal ditolak
        // pada field yang sama (tanpa pembulatan diam-diam).
        foreach (['1e1', '25', '0', '7.505'] as $invalidHours) {
            try {
                $service->create([
                    'project_id' => $project->id,
                    'report_date' => '2026-03-05',
                    'equipment_entries' => [['equipment_id' => $equipment->id, 'operating_hours' => $invalidHours]],
                ], $actor);
                $this->fail("operating_hours {$invalidHours} harus ValidationException equipment_entries.0.operating_hours.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('equipment_entries.0.operating_hours', $e->errors());
            }
        }

        // Equipment nonaktif tidak usable.
        try {
            $service->create([
                'project_id' => $project->id,
                'report_date' => '2026-03-05',
                'equipment_entries' => [['equipment_id' => $inactiveEquipment->id, 'operating_hours' => '7.50']],
            ], $actor);
            $this->fail('Equipment nonaktif harus EQUIPMENT_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('EQUIPMENT_NOT_USABLE', $e->getMessage());
        }

        $this->assertSame(0, DailyReport::query()->count());
    }

    public function test_invalid_report_date_formats_are_rejected(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(DailyReportService::class);

        foreach (['05/03/2026', '2026-02-30'] as $invalidDate) {
            try {
                $service->create([
                    'project_id' => $project->id,
                    'report_date' => $invalidDate,
                ], $actor);
                $this->fail("report_date {$invalidDate} harus ValidationException field report_date.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('report_date', $e->errors());
            }
        }

        $this->assertSame(0, DailyReport::query()->count());
    }

    public function test_closed_project_rejects_create(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED,
        ]);
        $this->useCompanyContext($actor);

        try {
            app(DailyReportService::class)->create([
                'project_id' => $closedProject->id,
                'report_date' => '2026-03-05',
            ], $actor);
            $this->fail('Create pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertSame(0, DailyReport::query()->count());
    }

    public function test_out_of_scope_actor_cannot_create(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherBranchActor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreignActor = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => $branch->id]);
        $service = app(DailyReportService::class);

        foreach ([$otherBranchActor, $foreignActor] as $outsideActor) {
            $this->useCompanyContext($outsideActor);

            try {
                $service->create([
                    'project_id' => $project->id,
                    'report_date' => '2026-03-05',
                ], $outsideActor);
                $this->fail('Aktor di luar scope harus AuthorizationException.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(0, DailyReport::query()->count());
    }

    public function test_client_uuid_must_be_valid_and_unused_within_company(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(DailyReportService::class);

        try {
            $service->create([
                'project_id' => $project->id,
                'report_date' => '2026-03-05',
                'client_uuid' => 'bukan-uuid',
            ], $actor);
            $this->fail('client_uuid tidak berformat UUID harus ValidationException field client_uuid.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('client_uuid', $e->errors());
        }

        $uuid = '123e4567-e89b-42d3-a456-426614174000';
        $report = $service->create([
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
            'client_uuid' => $uuid,
        ], $actor);
        $this->assertSame($uuid, $report->client_uuid);

        try {
            $service->create([
                'project_id' => $project->id,
                'report_date' => '2026-03-06',
                'client_uuid' => $uuid,
            ], $actor);
            $this->fail('client_uuid yang sudah terpakai harus ValidationException field client_uuid.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('client_uuid', $e->errors());
        }
    }

    public function test_lock_by_approved_progress_locks_report_with_one_audit(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(DailyReportService::class);

        $report = $service->create([
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
        ], $actor);

        // Dari Draft method tidak meledak (jalur handler Task 5 dari Submitted).
        $service->lockByApprovedProgress($report->id, (int) $actor->id);
        $fresh = $report->fresh();
        $this->assertSame('Locked', $fresh->status);
        $this->assertNotNull($fresh->locked_at);
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DailyReport::class)
            ->where('auditable_id', $report->id)
            ->where('event', 'locked')
            ->count());

        // Laporan yang sudah Locked: no-op, tanpa audit kedua.
        $service->lockByApprovedProgress($report->id, (int) $actor->id);
        $this->assertSame('Locked', $report->fresh()->status);
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', DailyReport::class)
            ->where('auditable_id', $report->id)
            ->where('event', 'locked')
            ->count());
    }

    public function test_filament_create_daily_report_persists_draft_with_children(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $equipment = Equipment::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true]);
        $actor->givePermissionTo(['field.daily-reports.view', 'field.daily-reports.create', 'field.daily-reports.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $this->get('/admin/daily-reports/create')->assertOk();

        Livewire::test(CreateDailyReport::class)
            ->fillForm([
                'project_id' => $project->id,
                'report_date' => '2026-03-05',
                'weather' => 'Hujan ringan',
                'manpower_entries' => [
                    ['worker_id' => $worker->id],
                ],
                'equipment_entries' => [
                    ['equipment_id' => $equipment->id, 'operating_hours' => '7.50'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('daily_reports', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'status' => 'Draft',
            'reported_by' => $actor->id,
        ]);
        $this->assertSame('2026-03-05', DailyReport::query()->sole()->report_date->format('Y-m-d'));
        $this->assertDatabaseHas('manpower_entries', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'worker_id' => $worker->id,
            'headcount' => 1,
        ]);
        $this->assertDatabaseHas('equipment_entries', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'equipment_id' => $equipment->id,
            'operating_hours' => '7.50',
        ]);
    }

    /**
     * Skenario dasar KNS/JKT/PRJ001.
     *
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $actor];
    }
}
