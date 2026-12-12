<?php

namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\Pages\ListContracts;
use App\Domains\Contract\Filament\Resources\Pages\ListProjects;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleMilestone;
use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleMilestones;
use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleTasks;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Filament\Resources\Pages\ListProjectPeriods;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ClosedProjectSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_closed_project_milestone_delete_action_is_hidden_and_policy_denies(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
        $milestone = ScheduleMilestone::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo(['engineering.schedule-milestones.view', 'engineering.schedule-milestones.delete']);
        $this->actingAs($actor);

        $this->assertFalse($actor->can('delete', $milestone));

        Livewire::test(ListScheduleMilestones::class)
            ->assertTableActionHidden('delete', $milestone);

        // Proyek terbuka tidak berubah: policy lolos dan aksi terlihat.
        $openMilestone = ScheduleMilestone::factory()->create(['company_id' => $company->id]);
        $this->assertTrue($actor->can('delete', $openMilestone));

        Livewire::test(ListScheduleMilestones::class)
            ->assertTableActionVisible('delete', $openMilestone);
    }

    public function test_closed_project_blocks_generic_delete_and_edit_surfaces(): void
    {
        // Satu test lintas-resource: untuk proyek Closed, policy update/
        // delete MENOLAK pada Project (delete), Contract, RabItem (edit
        // generik), dan DocumentAttachment proyek Closed (edit generik
        // ShopDrawing/Attachment), sementara proyek terbuka tetap lolos.
        // Service path tidak diubah (sudah digerbang PROJECT_CLOSED) —
        // test ini adalah penahan permukaan UI/policy-nya.
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
        $open = Project::factory()->create(['company_id' => $company->id, 'status' => 'Active']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo([
            'contract.projects.delete', 'contract.contracts.delete', 'contract.contracts.update',
            'engineering.rab-items.update', 'documents.attachments.manage',
        ]);

        $contract = Contract::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $item = RabItem::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $closed->id, 'status' => 'Submitted',
        ]);

        $this->assertFalse($actor->can('delete', $closed));
        $this->assertTrue($actor->can('delete', $open));
        $this->assertFalse($actor->can('delete', $contract));
        $this->assertFalse($actor->can('update', $contract));
        $this->assertFalse($actor->can('update', $item));
        $this->assertFalse($actor->can('update', $attachment));

        // Attachment tanpa proyek (project_id null) tidak terpengaruh gerbang ini.
        $freeAttachment = DocumentAttachment::factory()->create(['company_id' => $company->id, 'project_id' => null]);
        $this->assertTrue($actor->can('update', $freeAttachment));
    }

    public function test_closed_project_delete_actions_are_hidden_in_project_contract_and_task_lists(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
        $open = Project::factory()->create(['company_id' => $company->id, 'status' => 'Active']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo([
            'contract.projects.view', 'contract.projects.delete', 'contract.projects.update',
            'contract.contracts.view', 'contract.contracts.delete', 'contract.contracts.update',
            'engineering.schedule-tasks.view', 'engineering.schedule-tasks.delete', 'engineering.schedule-tasks.update',
        ]);
        $this->actingAs($actor);

        $closedContract = Contract::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $openContract = Contract::factory()->create(['company_id' => $company->id, 'project_id' => $open->id]);
        $closedTask = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $openTask = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $open->id]);

        Livewire::test(ListProjects::class)
            ->assertTableActionHidden('delete', $closed)
            ->assertTableActionVisible('delete', $open);

        Livewire::test(ListContracts::class)
            ->assertTableActionHidden('delete', $closedContract)
            ->assertTableActionVisible('delete', $openContract);

        Livewire::test(ListScheduleTasks::class)
            ->assertTableActionHidden('delete', $closedTask)
            ->assertTableActionVisible('delete', $openTask);
    }

    public function test_closed_project_is_not_offered_in_milestone_create_project_options(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closed = Project::factory()->create([
            'company_id' => $company->id, 'status' => 'Closed', 'name' => 'Proyek Tertutup Milestone',
        ]);
        $open = Project::factory()->create([
            'company_id' => $company->id, 'status' => 'Active', 'name' => 'Proyek Terbuka Milestone',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo(['engineering.schedule-milestones.view', 'engineering.schedule-milestones.create']);
        $this->actingAs($actor);

        $this->get('/admin/schedule-milestones/create')->assertOk();

        // Opsi select relasi tidak dirender sebagai teks halaman (diambil
        // lewat Livewire), jadi buktinya perilaku form: proyek Closed
        // bukan opsi valid (submit ditolak pada field project_id),
        // proyek terbuka tetap dapat dipilih dan tersimpan.
        Livewire::test(CreateScheduleMilestone::class)
            ->fillForm([
                'project_id' => $closed->id,
                'code' => 'PHO', 'name' => 'Serah terima sementara',
                'planned_date' => '2026-01-10',
            ])
            ->call('create')
            ->assertHasFormErrors(['project_id']);

        $this->assertDatabaseCount('schedule_milestones', 0);

        Livewire::test(CreateScheduleMilestone::class)
            ->fillForm([
                'project_id' => $open->id,
                'code' => 'PHO', 'name' => 'Serah terima sementara',
                'planned_date' => '2026-01-10',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedule_milestones', [
            'company_id' => $company->id,
            'project_id' => $open->id,
            'code' => 'PHO',
        ]);
    }

    public function test_closed_project_blocks_guarantee_and_rab_family_policies(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
        $open = Project::factory()->create(['company_id' => $company->id, 'status' => 'Active']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo([
            'contract.contracts.update', 'contract.contracts.delete',
            'engineering.rab-revisions.update', 'engineering.rab-revisions.delete',
            'engineering.rab-items.update', 'engineering.rab-items.delete',
        ]);

        $closedContract = Contract::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $openContract = Contract::factory()->create(['company_id' => $company->id, 'project_id' => $open->id]);
        $closedRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $closed->id, 'contract_id' => $closedContract->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);
        $openRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $open->id, 'contract_id' => $openContract->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);

        $records = [
            [ContractGuarantee::factory()->create(['company_id' => $company->id, 'contract_id' => $closedContract->id]),
                ContractGuarantee::factory()->create(['company_id' => $company->id, 'contract_id' => $openContract->id])],
            [$closedRevision, $openRevision],
            [RabItem::factory()->create([
                'company_id' => $company->id, 'project_id' => $closed->id, 'rab_revision_id' => $closedRevision->id,
            ]), RabItem::factory()->create([
                'company_id' => $company->id, 'project_id' => $open->id, 'rab_revision_id' => $openRevision->id,
            ])],
        ];

        foreach ($records as [$closedRecord, $openRecord]) {
            $this->assertFalse($actor->can('update', $closedRecord), 'Update record proyek Closed harus ditolak.');
            $this->assertFalse($actor->can('delete', $closedRecord), 'Delete record proyek Closed harus ditolak.');
            $this->assertTrue($actor->can('update', $openRecord), 'Update record proyek terbuka harus lolos.');
            $this->assertTrue($actor->can('delete', $openRecord), 'Delete record proyek terbuka harus lolos.');
        }
    }

    public function test_closed_project_blocks_schedule_child_policies(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
        $open = Project::factory()->create(['company_id' => $company->id, 'status' => 'Active']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo([
            'engineering.schedule-tasks.update', 'engineering.schedule-tasks.delete',
            'engineering.schedule-milestones.update', 'engineering.schedule-milestones.delete',
            'engineering.schedule-dependencies.update', 'engineering.schedule-dependencies.delete',
            'engineering.schedule-allocations.update', 'engineering.schedule-allocations.delete',
        ]);

        $closedTask = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $openTask = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $open->id]);
        $closedRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $closed->id, 'status' => RabRevision::STATUS_DRAFT,
        ]);
        $openRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $open->id, 'status' => RabRevision::STATUS_DRAFT,
        ]);
        $closedItem = RabItem::factory()->create([
            'company_id' => $company->id, 'project_id' => $closed->id, 'rab_revision_id' => $closedRevision->id,
        ]);
        $openItem = RabItem::factory()->create([
            'company_id' => $company->id, 'project_id' => $open->id, 'rab_revision_id' => $openRevision->id,
        ]);
        $closedTask2 = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]);
        $openTask2 = ScheduleTask::factory()->create(['company_id' => $company->id, 'project_id' => $open->id]);

        $records = [
            [$closedTask, $openTask],
            [ScheduleMilestone::factory()->create(['company_id' => $company->id, 'project_id' => $closed->id]),
                ScheduleMilestone::factory()->create(['company_id' => $company->id, 'project_id' => $open->id])],
            [ScheduleTaskDependency::factory()->create([
                'company_id' => $company->id, 'project_id' => $closed->id,
                'predecessor_task_id' => $closedTask->id, 'successor_task_id' => $closedTask2->id,
            ]), ScheduleTaskDependency::factory()->create([
                'company_id' => $company->id, 'project_id' => $open->id,
                'predecessor_task_id' => $openTask->id, 'successor_task_id' => $openTask2->id,
            ])],
            [ScheduleTaskRabAllocation::factory()->create([
                'company_id' => $company->id, 'project_id' => $closed->id,
                'schedule_task_id' => $closedTask->id, 'rab_item_id' => $closedItem->id,
            ]), ScheduleTaskRabAllocation::factory()->create([
                'company_id' => $company->id, 'project_id' => $open->id,
                'schedule_task_id' => $openTask->id, 'rab_item_id' => $openItem->id,
            ])],
        ];

        foreach ($records as [$closedRecord, $openRecord]) {
            $this->assertFalse($actor->can('update', $closedRecord), 'Update record proyek Closed harus ditolak.');
            $this->assertFalse($actor->can('delete', $closedRecord), 'Delete record proyek Closed harus ditolak.');
            $this->assertTrue($actor->can('update', $openRecord), 'Update record proyek terbuka harus lolos.');
            $this->assertTrue($actor->can('delete', $openRecord), 'Delete record proyek terbuka harus lolos.');
        }
    }

    public function test_open_period_of_closed_project_cannot_be_edited_or_deleted(): void
    {
        // Ruling C-07: periode Open milik proyek Closed pun tertutup
        // untuk Edit/Delete generik (policy + visibilitas aksi).
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $closed = Project::factory()->create(['company_id' => $company->id, 'status' => 'Closed']);
        $open = Project::factory()->create(['company_id' => $company->id, 'status' => 'Active']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('platform.periods.manage');
        $this->actingAs($actor);

        $closedProjectPeriod = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $closed->id,
            'year' => 2026, 'month' => 1, 'status' => ProjectPeriod::STATUS_OPEN,
        ]);
        $openProjectPeriod = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => $open->id,
            'year' => 2026, 'month' => 1, 'status' => ProjectPeriod::STATUS_OPEN,
        ]);
        $companyPeriod = ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'project_id' => null,
            'year' => 2026, 'month' => 2, 'status' => ProjectPeriod::STATUS_OPEN,
        ]);

        $this->assertFalse($actor->can('update', $closedProjectPeriod));
        $this->assertFalse($actor->can('delete', $closedProjectPeriod));
        $this->assertTrue($actor->can('update', $openProjectPeriod));
        $this->assertTrue($actor->can('delete', $openProjectPeriod));

        // Periode tanpa proyek pemilik tidak terpengaruh gerbang proyek.
        $this->assertTrue($actor->can('update', $companyPeriod));
        $this->assertTrue($actor->can('delete', $companyPeriod));

        Livewire::test(ListProjectPeriods::class)
            ->assertTableActionHidden('edit', $closedProjectPeriod)
            ->assertTableActionHidden('delete', $closedProjectPeriod)
            ->assertTableActionVisible('edit', $openProjectPeriod)
            ->assertTableActionVisible('delete', $openProjectPeriod)
            ->assertTableActionVisible('edit', $companyPeriod)
            ->assertTableActionVisible('delete', $companyPeriod);
    }
}
