<?php

namespace Tests\Feature\HSE;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Filament\Resources\Pages\CreateIncident;
use App\Domains\HSE\Filament\Resources\Pages\CreateSafetyInspection;
use App\Domains\HSE\Filament\Resources\Pages\ListSafetyInspections;
use App\Domains\HSE\Models\Incident;
use App\Domains\HSE\Models\SafetyInspection;
use App\Domains\HSE\Policies\IncidentPolicy;
use App\Domains\HSE\Policies\SafetyInspectionPolicy;
use App\Domains\HSE\Services\IncidentService;
use App\Domains\HSE\Services\SafetyInspectionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SafetyInspectionIncidentTest extends TestCase
{
    use RefreshDatabase;

    public function test_safety_inspection_create_and_follow_up_completion(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(SafetyInspectionService::class);

        $inspection = $service->create([
            'project_id' => $project->id, 'inspection_date' => '2026-03-10',
            'location' => 'Zona A', 'findings' => 'APD sebagian pekerja tidak lengkap.',
            'follow_up_notes' => 'Ganti APD dan brief ulang.',
        ], $actor);
        $this->assertNull($inspection->follow_up_completed_at);
        $this->assertSame((int) $actor->id, (int) $inspection->inspected_by);
        $this->assertSame((int) $project->id, (int) $inspection->project_id);
        $this->assertSame((int) $company->id, (int) $inspection->company_id);
        $this->assertSame((int) $branch->id, (int) $inspection->branch_id);
        $this->assertSame('2026-03-10', $inspection->inspection_date->toDateString());

        $done = $service->completeFollowUp($inspection->id, [], $actor);
        $this->assertNotNull($done->follow_up_completed_at);
        $this->assertSame($actor->id, $done->follow_up_completed_by);
        // Notes lama dipertahankan bila completeFollowUp tanpa notes baru.
        $this->assertSame('Ganti APD dan brief ulang.', $done->follow_up_notes);
        $this->assertSame(1, $this->auditCount(SafetyInspection::class, $inspection->id, 'follow_up_completed'));
        $this->assertSame(0, $this->auditCount(SafetyInspection::class, $inspection->id, 'updated'));

        // Penyelesaian kedua -> SAFETY_INSPECTION_FOLLOW_UP_ALREADY_COMPLETED.
        $this->assertDomainCode(
            fn () => $service->completeFollowUp($inspection->id, [], $actor),
            'SAFETY_INSPECTION_FOLLOW_UP_ALREADY_COMPLETED',
        );
        $this->assertSame(1, $this->auditCount(SafetyInspection::class, $inspection->id, 'follow_up_completed'));
    }

    public function test_incident_records_type_severity_follow_up_and_period_gate(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(IncidentService::class);
        $payload = [
            'project_id' => $project->id, 'incident_date' => '2026-03-10',
            'incident_type' => 'Cedera ringan', 'severity' => 'Ringan',
            'description' => 'Pekerja tergelincir di area basah.',
        ];

        // incident_type/severity teks bebas wajib; create pada tanggal
        // periode Closed -> PERIOD_CLOSED sebelum record lahir.
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PERIOD_CLOSED');
        $this->assertSame(0, Incident::query()->count());

        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        // Nilai teks bebas di luar daftar karangan apa pun diterima apa adanya.
        $payload['incident_type'] = 'Near miss — hampir tertimpa material';
        $payload['severity'] = 'Tinggi (potensi)';
        $incident = $service->create($payload, $actor);
        $this->assertSame('Near miss — hampir tertimpa material', $incident->incident_type);
        $this->assertSame('Tinggi (potensi)', $incident->severity);
        $this->assertSame((int) $actor->id, (int) $incident->reported_by);
        $this->assertNull($incident->follow_up_completed_at);
        $this->assertNull($incident->follow_up_completed_by);

        $done = $service->completeFollowUp($incident->id, [
            'follow_up_notes' => 'Area dipasangi rambu licin.',
        ], $actor);
        $this->assertNotNull($done->follow_up_completed_at);
        $this->assertSame((int) $actor->id, (int) $done->follow_up_completed_by);
        $this->assertSame('Area dipasangi rambu licin.', $done->follow_up_notes);
        $this->assertSame(1, $this->auditCount(Incident::class, $incident->id, 'follow_up_completed'));
        $this->assertSame(0, $this->auditCount(Incident::class, $incident->id, 'updated'));
    }

    public function test_incident_create_validation_and_follow_up(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(IncidentService::class);
        $base = [
            'project_id' => $project->id, 'incident_date' => '2026-03-10',
            'incident_type' => 'Cedera ringan', 'severity' => 'Ringan',
            'description' => 'Pekerja tergelincir.',
        ];

        // Field wajib kosong sesudah trim -> ValidationException field bersangkutan.
        foreach (['incident_type', 'severity', 'description'] as $field) {
            $payload = $base;
            $payload[$field] = '   ';
            $this->assertValidationField(fn () => $service->create($payload, $actor), $field);
        }

        // Tanggal parse ketat: format lain dan eksponen numerik ditolak.
        $payload = $base;
        $payload['incident_date'] = '10/03/2026';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'incident_date');
        $payload['incident_date'] = '2.026e3';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'incident_date');
        $this->assertSame(0, Incident::query()->count());

        // reported_by lintas company ditolak pada field bersangkutan.
        $outsider = User::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);
        $payload = $base;
        $payload['reported_by'] = $outsider->id;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'reported_by');
        $this->assertSame(0, Incident::query()->count());

        // complete dengan follow_up_notes baru mengganti notes; complete kedua ditolak.
        $incident = $service->create($base + ['follow_up_notes' => 'Catatan awal.'], $actor);
        $done = $service->completeFollowUp($incident->id, [
            'follow_up_notes' => '  Investigasi selesai; pagar dipasang.  ',
        ], $actor);
        $this->assertSame('Investigasi selesai; pagar dipasang.', $done->follow_up_notes);
        $this->assertDomainCode(
            fn () => $service->completeFollowUp($incident->id, [], $actor),
            'INCIDENT_FOLLOW_UP_ALREADY_COMPLETED',
        );
    }

    public function test_k3_create_rejects_closed_project_and_out_of_scope_actor(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $inspections = app(SafetyInspectionService::class);
        $incidents = app(IncidentService::class);
        $inspectionPayload = ['project_id' => $project->id, 'inspection_date' => '2026-03-10'];
        $incidentPayload = [
            'project_id' => $project->id, 'incident_date' => '2026-03-10',
            'incident_type' => 'Cedera ringan', 'severity' => 'Ringan',
            'description' => 'Pekerja tergelincir.',
        ];

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(fn () => $inspections->create($inspectionPayload, $actor), 'PROJECT_CLOSED');
        $this->assertDomainCode(fn () => $incidents->create($incidentPayload, $actor), 'PROJECT_CLOSED');
        $project->forceFill(['status' => Project::STATUS_ACTIVE])->saveQuietly();

        $outsider = User::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);
        foreach ([
            fn () => $inspections->create($inspectionPayload, $outsider),
            fn () => $incidents->create($incidentPayload, $outsider),
        ] as $call) {
            try {
                $call();
                $this->fail('Harus melempar AuthorizationException untuk aktor di luar scope.');
            } catch (AuthorizationException) {
                $this->assertSame(0, SafetyInspection::query()->count());
                $this->assertSame(0, Incident::query()->count());
            }
        }

        // inspected_by lintas company ditolak pada field bersangkutan.
        $payload = $inspectionPayload;
        $payload['inspected_by'] = $outsider->id;
        $this->assertValidationField(fn () => $inspections->create($payload, $actor), 'inspected_by');
    }

    public function test_k3_reads_remain_lenient_on_closed_project(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'hse.safety-inspections.view', 'hse.safety-inspections.create', 'hse.safety-inspections.update',
            'hse.incidents.view', 'hse.incidents.create', 'hse.incidents.update',
        ]);
        $inspection = app(SafetyInspectionService::class)->create([
            'project_id' => $project->id, 'inspection_date' => '2026-03-10',
            'location' => 'Zona A',
        ], $actor);
        $incident = app(IncidentService::class)->create([
            'project_id' => $project->id, 'incident_date' => '2026-03-10',
            'incident_type' => 'Cedera ringan', 'severity' => 'Ringan',
            'description' => 'Pekerja tergelincir.',
        ], $actor);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        // Baca view tetap lenient pada proyek Closed (histori terbaca).
        $this->assertTrue(app(SafetyInspectionPolicy::class)->view($actor, $inspection));
        $this->assertTrue(app(IncidentPolicy::class)->view($actor, $incident));
        // Gerbang completeFollowUp menolak proyek Closed.
        $this->assertFalse(app(SafetyInspectionPolicy::class)->update($actor, $inspection));
        $this->assertFalse(app(IncidentPolicy::class)->update($actor, $incident));

        // Create tetap PROJECT_CLOSED; completeFollowUp juga ditolak.
        $this->assertDomainCode(
            fn () => app(SafetyInspectionService::class)->create([
                'project_id' => $project->id, 'inspection_date' => '2026-03-11',
            ], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertDomainCode(
            fn () => app(SafetyInspectionService::class)->completeFollowUp($inspection->id, [], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertDomainCode(
            fn () => app(IncidentService::class)->completeFollowUp($incident->id, [], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertNull($inspection->fresh()->follow_up_completed_at);
        $this->assertNull($incident->fresh()->follow_up_completed_at);

        // List tetap menampilkan record proyek Closed.
        $this->actingAs($actor);
        Livewire::test(ListSafetyInspections::class)
            ->assertCanSeeTableRecords([$inspection]);
    }

    public function test_complete_follow_up_does_not_require_open_period(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $inspection = app(SafetyInspectionService::class)->create([
            'project_id' => $project->id, 'inspection_date' => '2026-03-10',
        ], $actor);
        $incident = app(IncidentService::class)->create([
            'project_id' => $project->id, 'incident_date' => '2026-03-10',
            'incident_type' => 'Cedera ringan', 'severity' => 'Ringan',
            'description' => 'Pekerja tergelincir.',
        ], $actor);

        // Periode ditutup sesudah create: completeFollowUp administratif
        // tetap berjalan TANPA ensureOpen (keputusan plan).
        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);
        $doneInspection = app(SafetyInspectionService::class)->completeFollowUp($inspection->id, [], $actor);
        $doneIncident = app(IncidentService::class)->completeFollowUp($incident->id, [], $actor);
        $this->assertNotNull($doneInspection->follow_up_completed_at);
        $this->assertNotNull($doneIncident->follow_up_completed_at);
    }

    public function test_filament_create_and_complete_follow_up_action_go_through_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'hse.safety-inspections.view', 'hse.safety-inspections.create', 'hse.safety-inspections.update',
            'hse.incidents.view', 'hse.incidents.create', 'hse.incidents.update',
        ]);
        $this->actingAs($actor);

        Livewire::test(CreateSafetyInspection::class)
            ->fillForm([
                'project_id' => $project->id,
                'inspection_date' => '2026-03-10',
                'location' => 'Zona B',
                'findings' => 'Rambu kurang.',
                'follow_up_notes' => 'Pasang rambu.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $inspection = SafetyInspection::query()->sole();
        $this->assertSame((int) $actor->id, (int) $inspection->inspected_by);

        Livewire::test(ListSafetyInspections::class)
            ->callTableAction('completeFollowUp', $inspection, data: [
                'follow_up_notes' => 'Rambu terpasang.',
            ])
            ->assertHasNoTableActionErrors();
        $this->assertNotNull($inspection->fresh()->follow_up_completed_at);
        $this->assertSame('Rambu terpasang.', $inspection->fresh()->follow_up_notes);

        Livewire::test(CreateIncident::class)
            ->fillForm([
                'project_id' => $project->id,
                'incident_date' => '2026-03-10',
                'incident_type' => 'Cedera ringan',
                'severity' => 'Ringan',
                'description' => 'Pekerja tergelincir.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $incident = Incident::query()->sole();
        $this->assertSame((int) $actor->id, (int) $incident->reported_by);
        $this->assertNull($incident->follow_up_completed_at);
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
     * @return array{Company, Branch, Project, User}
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

        return [$company, $branch, $project, $actor];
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
