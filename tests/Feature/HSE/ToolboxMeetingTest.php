<?php

namespace Tests\Feature\HSE;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Filament\Resources\Pages\CreateToolboxMeeting;
use App\Domains\HSE\Filament\Resources\Pages\ListToolboxMeetings;
use App\Domains\HSE\Filament\Resources\ToolboxMeetingResource;
use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\HSE\Policies\ToolboxMeetingPolicy;
use App\Domains\HSE\Services\ToolboxMeetingService;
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

class ToolboxMeetingTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_toolbox_meeting_records_topic_and_ppe_check(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        $meeting = app(ToolboxMeetingService::class)->create([
            'project_id' => $project->id, 'meeting_date' => '2026-03-10',
            'topic' => 'Keselamatan galian dan APD',
            'ppe_check_notes' => 'Semua kru helm dan sepatu lengkap; 1 rompi diganti.',
            'attendees_notes' => 'Kru bekisting 8 orang + subkon galian.',
        ], $actor);
        $this->assertSame('Keselamatan galian dan APD', $meeting->topic);
        $this->assertStringContainsString('rompi', $meeting->ppe_check_notes);
        $this->assertSame($actor->id, $meeting->led_by);
        $this->assertSame('Kru bekisting 8 orang + subkon galian.', $meeting->attendees_notes);
        $this->assertSame((int) $project->id, (int) $meeting->project_id);
        $this->assertSame((int) $company->id, (int) $meeting->company_id);
        $this->assertSame((int) $branch->id, (int) $meeting->branch_id);
        $this->assertSame('2026-03-10', $meeting->meeting_date->toDateString());
        $this->assertSame(1, $this->auditCount(ToolboxMeeting::class, $meeting->id, 'created'));

        // Fillable persis Interfaces: tidak ada relasi/field
        // attendance_id/worker_id (daftar hadir naratif semata).
        $prototype = ToolboxMeeting::factory()->make();
        $this->assertSame([
            'company_id',
            'branch_id',
            'project_id',
            'meeting_date',
            'led_by',
            'topic',
            'notes',
            'ppe_check_notes',
            'attendees_notes',
        ], $prototype->getFillable());
        $this->assertFalse(method_exists($prototype, 'attendance'));
        $this->assertFalse(method_exists($prototype, 'worker'));
    }

    public function test_toolbox_meeting_validation_period_and_closed_gates(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(ToolboxMeetingService::class);
        $base = [
            'project_id' => $project->id, 'meeting_date' => '2026-03-10',
            'topic' => 'Keselamatan galian dan APD',
            'ppe_check_notes' => 'Semua kru helm dan sepatu lengkap.',
        ];

        // Topic kosong sesudah trim -> field topic.
        $payload = $base;
        $payload['topic'] = '   ';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'topic');

        // Tanggal parse ketat Y-m-d: format lain dan tanggal kalender
        // tidak nyata ditolak pada field meeting_date.
        $payload = $base;
        $payload['meeting_date'] = '10/03/2026';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'meeting_date');
        $payload['meeting_date'] = '2026-02-30';
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'meeting_date');
        $this->assertSame(0, ToolboxMeeting::query()->count());

        // led_by lintas company ditolak pada field led_by.
        $outsider = User::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);
        $payload = $base;
        $payload['led_by'] = $outsider->id;
        $this->assertValidationField(fn () => $service->create($payload, $actor), 'led_by');
        $this->assertSame(0, ToolboxMeeting::query()->count());

        // Periode Closed untuk meeting_date -> PERIOD_CLOSED sebelum record lahir.
        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);
        $this->assertDomainCode(fn () => $service->create($base, $actor), 'PERIOD_CLOSED');
        $this->assertSame(0, ToolboxMeeting::query()->count());
        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        // Proyek Closed -> PROJECT_CLOSED.
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(fn () => $service->create($base, $actor), 'PROJECT_CLOSED');
        $this->assertSame(0, ToolboxMeeting::query()->count());
        $project->forceFill(['status' => Project::STATUS_ACTIVE])->saveQuietly();

        // Aktor luar scope ditolak.
        try {
            $service->create($base, $outsider);
            $this->fail('Harus melempar AuthorizationException untuk aktor di luar scope.');
        } catch (AuthorizationException) {
            $this->assertSame(0, ToolboxMeeting::query()->count());
        }
    }

    public function test_toolbox_meeting_reads_remain_lenient_on_closed_project(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'hse.toolbox-meetings.view', 'hse.toolbox-meetings.create',
        ]);
        $meeting = app(ToolboxMeetingService::class)->create([
            'project_id' => $project->id, 'meeting_date' => '2026-03-10',
            'topic' => 'Keselamatan galian dan APD',
        ], $actor);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        // Baca view tetap lenient pada proyek Closed (histori terbaca);
        // create tetap PROJECT_CLOSED.
        $this->assertTrue(app(ToolboxMeetingPolicy::class)->view($actor, $meeting));
        $this->assertDomainCode(
            fn () => app(ToolboxMeetingService::class)->create([
                'project_id' => $project->id, 'meeting_date' => '2026-03-11',
                'topic' => 'Toolbox berikutnya',
            ], $actor),
            'PROJECT_CLOSED',
        );

        // List tetap menampilkan record proyek Closed.
        $this->actingAs($actor);
        Livewire::test(ListToolboxMeetings::class)
            ->assertCanSeeTableRecords([$meeting]);
    }

    public function test_filament_create_toolbox_meeting_goes_through_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'hse.toolbox-meetings.view', 'hse.toolbox-meetings.create',
        ]);
        $this->actingAs($actor);

        Livewire::test(CreateToolboxMeeting::class)
            ->fillForm([
                'project_id' => $project->id,
                'meeting_date' => '2026-03-10',
                'topic' => 'Keselamatan galian dan APD',
                'ppe_check_notes' => 'Semua kru helm dan sepatu lengkap; 1 rompi diganti.',
                'attendees_notes' => 'Kru bekisting 8 orang + subkon galian.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $meeting = ToolboxMeeting::query()->sole();
        $this->assertSame((int) $actor->id, (int) $meeting->led_by);
        $this->assertSame('Keselamatan galian dan APD', $meeting->topic);
        $this->assertStringContainsString('rompi', $meeting->ppe_check_notes);

        // Tanpa permukaan edit/hapus: resource mengunci canEdit/canDelete.
        $this->assertFalse(ToolboxMeetingResource::canEdit($meeting));
        $this->assertFalse(ToolboxMeetingResource::canDelete($meeting));
        $this->assertFalse(ToolboxMeetingResource::canDeleteAny());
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
