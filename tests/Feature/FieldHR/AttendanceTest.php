<?php

namespace Tests\Feature\FieldHR;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ManpowerEntry;
use App\Domains\FieldHR\Filament\Resources\AttendanceResource;
use App\Domains\FieldHR\Filament\Resources\Pages\CreateAttendance;
use App\Domains\FieldHR\Filament\Resources\Pages\EditAttendance;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\FieldHR\Policies\AttendancePolicy;
use App\Domains\FieldHR\Services\AttendanceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_worker_attendance_present_and_absent(): void
    {
        [$company, $branch, $project, $actor, $worker, $otherWorker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        $today = app(AttendanceService::class)->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor);
        $this->assertSame(1, $today->headcount);
        $this->assertSame($actor->id, $today->recorded_by);
        $this->assertSame((int) $project->id, (int) $today->project_id);
        $this->assertSame((int) $company->id, (int) $today->company_id);
        $this->assertSame((int) $branch->id, (int) $today->branch_id);
        $this->assertSame('2026-03-10', $today->work_date->toDateString());
        $this->assertNull($today->subcontractor_id);
        $this->assertNull($today->daily_report_id);
        $this->assertSame(1, $this->auditCount(Attendance::class, $today->id, 'created'));

        $absent = app(AttendanceService::class)->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Absent', 'worker_id' => $otherWorker->id,
        ], $actor);
        $this->assertSame('Absent', $absent->status); // absen sah tanpa manpower

        // Fillable persis Interfaces Task 7.
        $prototype = Attendance::factory()->make();
        $this->assertSame([
            'company_id',
            'branch_id',
            'project_id',
            'daily_report_id',
            'worker_id',
            'subcontractor_id',
            'headcount',
            'trade',
            'work_date',
            'status',
            'notes',
            'recorded_by',
        ], $prototype->getFillable());
        $this->assertSame('Present', Attendance::STATUS_PRESENT);
        $this->assertSame('Absent', Attendance::STATUS_ABSENT);
        $this->assertSame('Sick', Attendance::STATUS_SICK);
        $this->assertSame('Leave', Attendance::STATUS_LEAVE);
    }

    public function test_attendance_duplicate_worker_day_is_rejected_on_create_and_update(): void
    {
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(AttendanceService::class);

        $first = $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor);

        // Create kedua worker sama pada tanggal sama -> duplikat.
        $this->assertDomainCode(fn () => $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Sick', 'worker_id' => $worker->id,
        ], $actor), 'ATTENDANCE_DUPLICATE');

        // Worker sama pada tanggal lain sah.
        $otherDay = $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-11',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor);

        // Update baris lain memindahkan work_date menabrak baris
        // existing -> kode sama, baris tidak berubah.
        $this->assertDomainCode(fn () => $service->update((int) $otherDay->id, [
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor), 'ATTENDANCE_DUPLICATE');
        $this->assertSame('2026-03-11', $otherDay->refresh()->work_date->toDateString());

        // Update baris itu sendiri tanpa perubahan tanggal lolos
        // anti-duplikat (mengecualikan diri sendiri).
        $updated = $service->update((int) $first->id, [
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Leave', 'worker_id' => $worker->id,
            'notes' => 'Cuti tahunan.',
        ], $actor);
        $this->assertSame('Leave', $updated->status);
        $this->assertSame('Cuti tahunan.', $updated->notes);
        $this->assertSame($actor->id, $updated->recorded_by);
        $this->assertSame(1, $this->auditCount(Attendance::class, $first->id, 'updated'));
    }

    public function test_attendance_requires_exactly_one_usable_source(): void
    {
        [$company, $branch, $project, $actor, $worker, $otherWorker, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(AttendanceService::class);
        $base = [
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present',
        ];

        // Keduanya terisi / keduanya kosong -> field source.
        $payload = $base;
        $payload['worker_id'] = $worker->id;
        $payload['subcontractor_id'] = $subcontractor->id;
        $payload['headcount'] = 4;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'source');
        $this->assertValidationField(fn () => $service->create($base, $actor), 'source');

        // Status di luar vocabulary empat nilai -> field status.
        $payload = $base;
        $payload['status'] = 'Alpha';
        $payload['worker_id'] = $worker->id;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'status');

        // Tanggal parse ketat Y-m-d.
        $payload = $base;
        $payload['work_date'] = '10/03/2026';
        $payload['worker_id'] = $worker->id;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'work_date');
        $payload['work_date'] = '2026-02-30';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'work_date');

        // Worker nonaktif -> ATTENDANCE_WORKER_NOT_USABLE.
        $inactiveWorker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'is_active' => false,
        ]);
        $payload = $base;
        $payload['worker_id'] = $inactiveWorker->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'ATTENDANCE_WORKER_NOT_USABLE');

        // Worker terarsip (soft-delete) -> tidak usable.
        $archivedWorker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $archivedWorker->delete();
        $payload = $base;
        $payload['worker_id'] = $archivedWorker->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'ATTENDANCE_WORKER_NOT_USABLE');

        // Worker lintas company -> tidak usable.
        $foreignWorker = Worker::factory()->create([
            'company_id' => Company::factory()->create()->id, 'branch_id' => null,
        ]);
        $payload = $base;
        $payload['worker_id'] = $foreignWorker->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'ATTENDANCE_WORKER_NOT_USABLE');

        // Worker headcount terisi selain 1 -> field headcount.
        $payload = $base;
        $payload['worker_id'] = $worker->id;
        $payload['headcount'] = 2;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'headcount');

        // Subkon nonaktif -> ATTENDANCE_SUBCONTRACTOR_NOT_USABLE.
        $inactiveSub = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'is_active' => false,
        ]);
        $payload = $base;
        $payload['subcontractor_id'] = $inactiveSub->id;
        $payload['headcount'] = 5;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'ATTENDANCE_SUBCONTRACTOR_NOT_USABLE');

        // Subkon headcount 0/absen -> field headcount.
        $payload = $base;
        $payload['subcontractor_id'] = $subcontractor->id;
        $payload['headcount'] = 0;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'headcount');
        unset($payload['headcount']);
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'headcount');

        $this->assertSame(0, Attendance::query()->count());
    }

    public function test_attendance_daily_report_link_must_match_project_and_date(): void
    {
        [$company, $branch, $project, $actor, $worker, $otherWorker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(AttendanceService::class);

        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
        ]);
        $reportOtherDate = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-11',
        ]);
        $reportOtherProject = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $otherProject->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-10',
        ]);
        $reportMatch = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-10',
            'status' => DailyReport::STATUS_SUBMITTED,
        ]);

        // Laporan tanggal lain -> mismatch.
        $this->assertDomainCode(fn () => $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
            'daily_report_id' => $reportOtherDate->id,
        ], $actor), 'ATTENDANCE_DAILY_REPORT_MISMATCH');

        // Laporan proyek lain -> mismatch.
        $this->assertDomainCode(fn () => $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
            'daily_report_id' => $reportOtherProject->id,
        ], $actor), 'ATTENDANCE_DAILY_REPORT_MISMATCH');

        // Tautan cocok sah walau status laporan Submitted (status
        // laporan tidak diperiksa — tautan penelusuran semata).
        $linked = $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
            'daily_report_id' => $reportMatch->id,
        ], $actor);
        $this->assertSame((int) $reportMatch->id, (int) $linked->daily_report_id);

        // Tanpa tautan tetap sah.
        $unlinked = $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Absent', 'worker_id' => $otherWorker->id,
        ], $actor);
        $this->assertNull($unlinked->daily_report_id);
    }

    public function test_attendance_posting_requires_open_period_and_open_project(): void
    {
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(AttendanceService::class);
        $base = [
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ];

        // Periode belum terdefinisi -> PERIOD_NOT_DEFINED sebelum tulis.
        $this->assertDomainCode(fn () => $service->create($base, $actor), 'PERIOD_NOT_DEFINED');
        $this->assertSame(0, Attendance::query()->count());

        // Periode Closed pada create -> PERIOD_CLOSED.
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);
        $this->assertDomainCode(fn () => $service->create($base, $actor), 'PERIOD_CLOSED');
        $this->assertSame(0, Attendance::query()->count());
        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        $record = $service->create($base, $actor);

        // Tanggal hasil update tanpa periode terdefinisi
        // (2026-04-10, belum ada baris periode April) ->
        // PERIOD_NOT_DEFINED pada tanggal baru.
        $this->assertDomainCode(fn () => $service->update((int) $record->id, [
            'project_id' => $project->id, 'work_date' => '2026-04-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor), 'PERIOD_NOT_DEFINED');
        $this->assertSame('2026-03-10', $record->refresh()->work_date->toDateString());

        // Periode Closed pada tanggal hasil update -> PERIOD_CLOSED.
        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);
        $moveWithinMarch = $base;
        $moveWithinMarch['work_date'] = '2026-03-12';
        $this->assertDomainCode(fn () => $service->update((int) $record->id, $moveWithinMarch, $actor), 'PERIOD_CLOSED');
        $this->assertSame('2026-03-10', $record->refresh()->work_date->toDateString());
        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        // Proyek Closed -> PROJECT_CLOSED pada create dan update.
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $nextDay = $base;
        $nextDay['work_date'] = '2026-03-13';
        $this->assertDomainCode(fn () => $service->create($nextDay, $actor), 'PROJECT_CLOSED');
        $this->assertDomainCode(fn () => $service->update((int) $record->id, $moveWithinMarch, $actor), 'PROJECT_CLOSED');
        $this->assertSame(1, Attendance::query()->count());
    }

    public function test_subcontractor_crew_attendance(): void
    {
        [$company, $branch, $project, $actor, $worker, $otherWorker, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(AttendanceService::class);

        // Satu baris kru per subkon/tanggal; headcount = ukuran kru.
        $crew = $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'subcontractor_id' => $subcontractor->id,
            'headcount' => 6, 'trade' => 'Galian',
        ], $actor);
        $this->assertSame(6, $crew->headcount);
        $this->assertSame((int) $subcontractor->id, (int) $crew->subcontractor_id);
        $this->assertNull($crew->worker_id);
        $this->assertSame('Galian', $crew->trade);

        // Baris kru kedua subkon sama tanggal sama -> duplikat.
        $this->assertDomainCode(fn () => $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Absent', 'subcontractor_id' => $subcontractor->id,
            'headcount' => 6,
        ], $actor), 'ATTENDANCE_DUPLICATE');

        // Baris worker pada tanggal sama tetap sah dan independen.
        $individual = $service->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor);
        $this->assertSame(1, $individual->headcount);
    }

    public function test_attendance_create_writes_nothing_to_manpower_entries(): void
    {
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        $report = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-10',
        ]);
        ManpowerEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'daily_report_id' => $report->id, 'worker_id' => $worker->id,
            'subcontractor_id' => null, 'headcount' => 1,
        ]);
        $before = ManpowerEntry::query()->count();
        $this->assertSame(1, $before);

        app(AttendanceService::class)->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Absent', 'worker_id' => $worker->id,
            'daily_report_id' => $report->id,
        ], $actor);

        // Entitas terpisah penuh (C-6): hitungan manpower tidak berubah.
        $this->assertSame($before, ManpowerEntry::query()->count());
        $this->assertSame(1, Attendance::query()->count());
    }

    public function test_attendance_reads_remain_lenient_on_closed_project_and_policy_gates_update(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'fieldhr.attendance.view', 'fieldhr.attendance.create', 'fieldhr.attendance.update',
        ]);
        $record = app(AttendanceService::class)->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $policy = app(AttendancePolicy::class);
        $this->assertTrue($policy->view($actor, $record));
        $this->assertFalse($policy->update($actor, $record));
        $this->assertTrue($policy->create($actor));
        $this->assertFalse($policy->delete($actor, $record));
    }

    public function test_filament_create_attendance_goes_through_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'fieldhr.attendance.view', 'fieldhr.attendance.create', 'fieldhr.attendance.update',
        ]);
        $this->actingAs($actor);

        Livewire::test(CreateAttendance::class)
            ->fillForm([
                'project_id' => $project->id,
                'work_date' => '2026-03-10',
                'status' => 'Present',
                'worker_id' => $worker->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = Attendance::query()->sole();
        $this->assertSame((int) $actor->id, (int) $record->recorded_by);
        $this->assertSame(1, $record->headcount);
        $this->assertFalse(AttendanceResource::canDelete($record));
        $this->assertFalse(AttendanceResource::canDeleteAny());
    }

    public function test_filament_edit_attendance_goes_through_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'fieldhr.attendance.view', 'fieldhr.attendance.create', 'fieldhr.attendance.update',
        ]);
        $record = app(AttendanceService::class)->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $worker->id,
        ], $actor);
        $this->actingAs($actor);

        Livewire::test(EditAttendance::class, ['record' => $record->id])
            ->fillForm([
                'status' => 'Sick',
                'notes' => 'Demam, istirahat di rumah.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $record->refresh();
        $this->assertSame('Sick', $record->status);
        $this->assertSame('Demam, istirahat di rumah.', $record->notes);
        $this->assertSame($actor->id, $record->recorded_by);
        $this->assertSame(1, $this->auditCount(Attendance::class, $record->id, 'updated'));
    }

    private function assertDomainCode(callable $callback, string $code): void
    {
        try {
            $callback();
            $this->fail("Harus melempar DomainException {$code}.");
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function assertValidationField(callable $callback, string $field): void
    {
        try {
            $callback();
            $this->fail("Harus melempar ValidationException field {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function auditCount(string $modelClass, int $recordId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', $modelClass)
            ->where('auditable_id', $recordId)
            ->where('event', $event)
            ->count();
    }

    /**
     * @return array{Company, Branch, Project, User, Worker, Worker, Subcontractor}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $worker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $otherWorker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $subcontractor = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);

        return [$company, $branch, $project, $actor, $worker, $otherWorker, $subcontractor];
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => $status,
        ]);
    }

    private function setPeriodStatus(Company $company, Branch $branch, Project $project, string $status): void
    {
        ProjectPeriod::query()
            ->where('project_id', $project->id)
            ->where('year', 2026)
            ->where('month', 3)
            ->firstOrFail()
            ->forceFill(['status' => $status])
            ->saveQuietly();
    }
}
