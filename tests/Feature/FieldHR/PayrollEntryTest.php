<?php

namespace Tests\Feature\FieldHR;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\FieldHR\Filament\Resources\Pages\CreatePayrollEntry;
use App\Domains\FieldHR\Filament\Resources\PayrollEntryResource;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\FieldHR\Policies\PayrollEntryPolicy;
use App\Domains\FieldHR\Services\AttendanceService;
use App\Domains\FieldHR\Services\PayrollEntryService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\Payable;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PayrollEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_payroll_entry_manual_amount_with_number(): void
    {
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);

        $entry = app(PayrollEntryService::class)->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '1500000', 'worker_id' => $worker->id,
        ], $actor);
        $this->assertSame('KNS-JKT-PRJ001-PAYROLL-2026-000001', $entry->number);
        $this->assertSame('1500000.00', $entry->amount);
        $this->assertSame($project->currency_code, $entry->currency_code);
        // Bukan kas dan bukan hutang dagang: tidak ada baris payable lahir.
        $this->assertSame(0, Payable::query()->count());

        $this->assertSame((int) $project->id, (int) $entry->project_id);
        $this->assertSame((int) $company->id, (int) $entry->company_id);
        $this->assertSame((int) $branch->id, (int) $entry->branch_id);
        $this->assertSame((int) $worker->id, (int) $entry->worker_id);
        $this->assertNull($entry->subcontractor_id);
        $this->assertNull($entry->rab_item_id);
        $this->assertSame('2026-03-01', $entry->period_start->toDateString());
        $this->assertSame('2026-03-31', $entry->period_end->toDateString());
        $this->assertSame($actor->id, $entry->recorded_by);
        $this->assertSame(1, $this->auditCount(PayrollEntry::class, (int) $entry->id, 'created'));

        // Fillable persis Interfaces Task 8 + `status` pelunasan
        // Tahap 7 Task 6 (default model/DB; tidak diisi form/service
        // pencatat upah).
        $prototype = PayrollEntry::factory()->make();
        $this->assertSame([
            'company_id',
            'branch_id',
            'project_id',
            'number',
            'worker_id',
            'subcontractor_id',
            'rab_item_id',
            'period_start',
            'period_end',
            'amount',
            'currency_code',
            'status',
            'notes',
            'recorded_by',
        ], $prototype->getFillable());
    }

    public function test_payroll_invalid_amount_is_rejected_before_number_allocation_and_both_period_ends_require_open_period(): void
    {
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PayrollEntryService::class);
        $base = [
            'project_id' => $project->id,
            'period_start' => '2026-02-15', 'period_end' => '2026-03-15',
            'amount' => '1000000', 'worker_id' => $worker->id,
        ];

        // Ujung awal Closed (Feb), ujung akhir Open (Mar) -> ditolak.
        $this->openPeriod($company, $branch, $project, 2026, 2, ProjectPeriod::STATUS_CLOSED);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);
        $this->assertDomainCode(fn () => $service->create($base, $actor), 'PERIOD_CLOSED');
        $this->assertSame(0, PayrollEntry::query()->count());

        // Sebaliknya: ujung awal Open, ujung akhir Closed -> ditolak.
        $this->setPeriodStatus($company, $branch, $project, 2026, 2, ProjectPeriod::STATUS_OPEN);
        $this->setPeriodStatus($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_CLOSED);
        $this->assertDomainCode(fn () => $service->create($base, $actor), 'PERIOD_CLOSED');
        $this->assertSame(0, PayrollEntry::query()->count());
        $this->setPeriodStatus($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);

        // start > end -> field period_end (sebelum ensureOpen/alokasi).
        $payload = $base;
        $payload['period_start'] = '2026-03-31';
        $payload['period_end'] = '2026-03-01';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'period_end');

        // Tanggal parse ketat Y-m-d per field.
        $payload = $base;
        $payload['period_start'] = '15/02/2026';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'period_start');
        $payload = $base;
        $payload['period_end'] = '2026-02-30';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'period_end');

        // Amount eksponen / >2 desimal / nol / negatif -> field amount,
        // tidak pernah dinormalisasi atau dibulatkan diam-diam.
        foreach (['1e6', '1.234', '0', '-5'] as $invalidAmount) {
            $payload = $base;
            $payload['amount'] = $invalidAmount;
            $this->assertValidationField(fn () => $service->create($payload, $actor), 'amount');
        }

        $this->assertSame(0, PayrollEntry::query()->count());

        // Semua penolakan di atas terjadi sebelum alokasi: create valid
        // berikutnya tetap sequence 000001 (nomor tidak terbakar).
        $entry = $service->create($base, $actor);
        $this->assertSame('KNS-JKT-PRJ001-PAYROLL-2026-000001', $entry->number);
    }

    public function test_payroll_requires_exactly_one_usable_source(): void
    {
        [$company, $branch, $project, $actor, $worker, $otherWorker, $subcontractor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(PayrollEntryService::class);
        $base = [
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '750000',
        ];

        // Keduanya terisi / keduanya kosong -> field source.
        $payload = $base;
        $payload['worker_id'] = $worker->id;
        $payload['subcontractor_id'] = $subcontractor->id;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'source');
        $this->assertValidationField(fn () => $service->create($base, $actor), 'source');

        // Worker nonaktif -> PAYROLL_WORKER_NOT_USABLE.
        $inactiveWorker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'is_active' => false,
        ]);
        $payload = $base;
        $payload['worker_id'] = $inactiveWorker->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PAYROLL_WORKER_NOT_USABLE');

        // Worker terarsip (soft-delete) -> tidak usable.
        $archivedWorker = Worker::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);
        $archivedWorker->delete();
        $payload = $base;
        $payload['worker_id'] = $archivedWorker->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PAYROLL_WORKER_NOT_USABLE');

        // Worker lintas company -> tidak usable.
        $foreignWorker = Worker::factory()->create([
            'company_id' => Company::factory()->create()->id, 'branch_id' => null,
        ]);
        $payload = $base;
        $payload['worker_id'] = $foreignWorker->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PAYROLL_WORKER_NOT_USABLE');

        // Subkon nonaktif -> PAYROLL_SUBCONTRACTOR_NOT_USABLE.
        $inactiveSub = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'is_active' => false,
        ]);
        $payload = $base;
        $payload['subcontractor_id'] = $inactiveSub->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PAYROLL_SUBCONTRACTOR_NOT_USABLE');

        // RabItem proyek lain -> PAYROLL_RAB_ITEM_NOT_USABLE.
        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
        ]);
        $foreignItem = $this->rabItem($company, $branch, $otherProject);
        $payload = $base;
        $payload['worker_id'] = $worker->id;
        $payload['rab_item_id'] = $foreignItem->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PAYROLL_RAB_ITEM_NOT_USABLE');

        // RabItem terarsip -> tidak usable.
        $archivedItem = $this->rabItem($company, $branch, $project);
        $archivedItem->delete();
        $payload['rab_item_id'] = $archivedItem->id;
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PAYROLL_RAB_ITEM_NOT_USABLE');

        $this->assertSame(0, PayrollEntry::query()->count());

        // Sumber subkon aktif + RabItem proyek sama sah; rab_item_id
        // tersimpan apa adanya sebagai tautan opsional.
        $item = $this->rabItem($company, $branch, $project);
        $crew = $service->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '9000000', 'subcontractor_id' => $subcontractor->id,
            'rab_item_id' => $item->id, 'notes' => 'Upah borongan galian.',
        ], $actor);
        $this->assertSame((int) $subcontractor->id, (int) $crew->subcontractor_id);
        $this->assertNull($crew->worker_id);
        $this->assertSame((int) $item->id, (int) $crew->rab_item_id);
        $this->assertSame('9000000.00', $crew->amount);
    }

    public function test_payroll_amount_is_never_derived_from_attendance(): void
    {
        [$company, $branch, $project, $actor, $worker, $otherWorker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);

        // Worker tanpa satu pun baris Attendance tetap dapat dibuatkan
        // entri upah manual untuk periode itu.
        $this->assertSame(0, Attendance::query()->where('worker_id', $worker->id)->count());
        $noAttendance = app(PayrollEntryService::class)->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '1234567.89', 'worker_id' => $worker->id,
        ], $actor);
        $this->assertSame('1234567.89', $noAttendance->amount);

        // Baris Present tidak mengubah amount: satu-satunya sumber
        // angka adalah input manual, bukan hitung hari hadir.
        app(AttendanceService::class)->create([
            'project_id' => $project->id, 'work_date' => '2026-03-10',
            'status' => 'Present', 'worker_id' => $otherWorker->id,
        ], $actor);
        $this->assertSame(1, Attendance::query()->where('worker_id', $otherWorker->id)->count());
        $withAttendance = app(PayrollEntryService::class)->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '250000', 'worker_id' => $otherWorker->id,
        ], $actor);
        $this->assertSame('250000.00', $withAttendance->amount);
    }

    public function test_payroll_closed_project_and_scope(): void
    {
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(PayrollEntryService::class);
        $base = [
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '1000000', 'worker_id' => $worker->id,
        ];

        // Aktor luar scope (company lain) -> AuthorizationException
        // sebelum alokasi nomor.
        $outsider = User::factory()->create([
            'company_id' => Company::factory()->create()->id, 'branch_id' => null,
        ]);
        try {
            $service->create($base, $outsider);
            $this->fail('Harus melempar AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Proyek Closed menolak pembuatan baru sebelum alokasi.
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(fn () => $service->create($base, $actor), 'PROJECT_CLOSED');
        $this->assertSame(0, PayrollEntry::query()->count());

        // Kedua penolakan tidak membakar nomor.
        $project->forceFill(['status' => Project::STATUS_ACTIVE])->saveQuietly();
        $entry = $service->create($base, $actor);
        $this->assertSame('KNS-JKT-PRJ001-PAYROLL-2026-000001', $entry->number);
    }

    public function test_payroll_two_periods_sum_to_manual_total_and_duplicate_person_period_is_allowed(): void
    {
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 2, ProjectPeriod::STATUS_OPEN);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(PayrollEntryService::class);

        $february = $service->create([
            'project_id' => $project->id,
            'period_start' => '2026-02-01', 'period_end' => '2026-02-28',
            'amount' => '1000000.50', 'worker_id' => $worker->id,
        ], $actor);
        $march = $service->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '2000000.25', 'worker_id' => $worker->id,
        ], $actor);

        // Rekap sederhana: jumlah manual kedua entri (bcadd di test) sama
        // dengan literal yang diharapkan — jumlah baris manual, bukan
        // turunan attendance/tarif.
        $this->assertSame('3000000.75', bcadd($february->amount, $march->amount, 2));

        // Duplikat (orang, periode) identik diperbolehkan (C-7): baris
        // kewajiban terpisah untuk orang+periode yang sama sah.
        $staged = $service->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '500000', 'worker_id' => $worker->id,
        ], $actor);
        $this->assertSame('500000.00', $staged->amount);
        $this->assertSame(3, PayrollEntry::query()->count());
    }

    public function test_payroll_policy_gates_read_lenient_and_no_update_surface(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'fieldhr.payroll-entries.view', 'fieldhr.payroll-entries.create',
        ]);
        $record = app(PayrollEntryService::class)->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '1000000', 'worker_id' => $worker->id,
        ], $actor);

        // Baca tetap lenient pada proyek Closed (histori terbaca).
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $policy = app(PayrollEntryPolicy::class);
        $this->assertTrue($policy->viewAny($actor));
        $this->assertTrue($policy->view($actor, $record));
        $this->assertTrue($policy->create($actor));
        $this->assertFalse($policy->delete($actor, $record));
        // Tidak ada permukaan edit: method update policy tidak ada.
        $this->assertFalse(method_exists($policy, 'update'));
        $this->assertFalse(PayrollEntryResource::canEdit($record));
        $this->assertFalse(PayrollEntryResource::canDelete($record));
        $this->assertFalse(PayrollEntryResource::canDeleteAny());
    }

    public function test_filament_create_payroll_entry_goes_through_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor, $worker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, 2026, 3, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'fieldhr.payroll-entries.view', 'fieldhr.payroll-entries.create',
        ]);
        $this->actingAs($actor);

        Livewire::test(CreatePayrollEntry::class)
            ->fillForm([
                'project_id' => $project->id,
                'period_start' => '2026-03-01',
                'period_end' => '2026-03-31',
                'amount' => '1500000',
                'worker_id' => $worker->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $record = PayrollEntry::query()->sole();
        $this->assertSame('KNS-JKT-PRJ001-PAYROLL-2026-000001', $record->number);
        $this->assertSame('1500000.00', $record->amount);
        $this->assertSame((int) $actor->id, (int) $record->recorded_by);
        $this->assertSame(0, Payable::query()->count());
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

    private function rabItem(Company $company, Branch $branch, Project $project): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000',
        ]);
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, int $year, int $month, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => $year, 'month' => $month,
            'status' => $status,
        ]);
    }

    private function setPeriodStatus(Company $company, Branch $branch, Project $project, int $year, int $month, string $status): void
    {
        ProjectPeriod::query()
            ->where('project_id', $project->id)
            ->where('year', $year)
            ->where('month', $month)
            ->firstOrFail()
            ->forceFill(['status' => $status])
            ->saveQuietly();
    }
}
