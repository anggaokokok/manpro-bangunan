<?php

namespace Tests\Feature\Quality;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Quality\Filament\Resources\Pages\CreateQualityInspection;
use App\Domains\Quality\Filament\Resources\Pages\ListQualityInspections;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Services\QualityInspectionService;
use App\Domains\Quality\Services\QualityPlanService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class QualityPlanInspectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_and_record_result_posts_inspection_with_signed_minutes(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        $inspection = app(QualityInspectionService::class)->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $this->assertSame('Draft', $inspection->status);
        $this->assertNull($inspection->result);
        $this->assertSame($actor->id, $inspection->requested_by);
        $this->assertSame((int) $project->id, (int) $inspection->project_id);

        $ba = app(QualityInspectionService::class)->attachEvidence(
            $inspection->id, 'signed_minutes', UploadedFile::fake()->create('ba.pdf'), $actor,
        );
        $this->assertSame('Submitted', $ba->status);
        $this->assertSame(QualityInspection::class, $ba->attachable_type);

        $recorded = app(QualityInspectionService::class)->recordResult($inspection->id, [
            'result' => 'Accepted',
        ], $actor);
        $this->assertSame('Recorded', $recorded->status);
        $this->assertSame('Accepted', $recorded->result);
        $this->assertSame($actor->id, $recorded->inspected_by);
        $this->assertNotNull($recorded->inspected_at);
        $this->assertSame('Accepted', app(QualityInspectionService::class)->gateResultForEntry($entry));

        // Tepat satu audit manual result_recorded; observer generik ditekan.
        $this->assertSame(1, $this->inspectionAuditCount($inspection->id, 'result_recorded'));
        $this->assertSame(0, $this->inspectionAuditCount($inspection->id, 'updated'));
    }

    public function test_inspection_draft_is_frozen_after_result_recorded(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(QualityInspectionService::class);

        $inspection = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'Checklist',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $service->attachEvidence($inspection->id, 'signed_minutes', UploadedFile::fake()->create('ba.pdf'), $actor);
        $service->recordResult($inspection->id, ['result' => 'Conditional'], $actor);

        $this->assertDomainCode(
            fn () => $service->updateDraft($inspection->id, [
                'rab_item_id' => $item->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '2026-03-11',
            ], $actor),
            'QUALITY_INSPECTION_NOT_DRAFT',
        );
        $this->assertDomainCode(
            fn () => $service->attachEvidence($inspection->id, 'other', UploadedFile::fake()->create('bukti.pdf'), $actor),
            'QUALITY_INSPECTION_NOT_ATTACHABLE',
        );
        $this->assertDomainCode(
            fn () => $service->recordResult($inspection->id, ['result' => 'Accepted'], $actor),
            'QUALITY_INSPECTION_NOT_DRAFT',
        );

        // BA tetap satu dan penolakan attach tidak meninggalkan file baru.
        $this->assertSame(1, $inspection->fresh()->attachments()->count());
        $this->assertSame(1, count(Storage::disk('s3')->allFiles()));
        $this->assertSame('Conditional', $inspection->fresh()->result);
    }

    public function test_record_result_requires_open_period(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(QualityInspectionService::class);

        $inspection = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);

        $this->assertDomainCode(
            fn () => $service->recordResult($inspection->id, ['result' => 'Accepted'], $actor),
            'PERIOD_NOT_DEFINED',
        );
        $this->assertSame('Draft', $inspection->fresh()->status);
        $this->assertNull($inspection->fresh()->result);

        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);

        $this->assertDomainCode(
            fn () => $service->recordResult($inspection->id, ['result' => 'Accepted'], $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame('Draft', $inspection->fresh()->status);
        $this->assertNull($inspection->fresh()->result);
        $this->assertSame(0, $this->inspectionAuditCount($inspection->id, 'result_recorded'));

        // Create Draft pada periode Closed yang sama tetap boleh (bukan posting).
        $draft = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $this->assertSame('Draft', $draft->status);
    }

    public function test_inspection_assignment_validation(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $otherItem = $this->rabItem($company, $branch, $project);
        $entryOfOtherItem = $this->progressEntry($company, $branch, $project, $actor, $otherItem);
        $service = app(QualityInspectionService::class);

        $archivedItem = $this->rabItem($company, $branch, $project);
        $archivedItem->delete();
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $archivedItem->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '2026-03-10',
            ], $actor),
            'QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE',
        );

        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id,
                'progress_entry_id' => $entryOfOtherItem->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '2026-03-10',
            ], $actor),
            'QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH',
        );

        $trashedEntry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $trashedEntry->delete();
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id,
                'progress_entry_id' => $trashedEntry->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '2026-03-10',
            ], $actor),
            'QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH',
        );

        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id,
                'inspection_type' => 'Audit',
                'inspection_date' => '2026-03-10',
            ], $actor),
            'inspection_type',
        );

        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '2026-02-30',
            ], $actor),
            'inspection_date',
        );

        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '10/03/2026',
            ], $actor),
            'inspection_date',
        );

        $otherCompanyUser = User::factory()->create(['company_id' => Company::factory()->create()->id]);

        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '2026-03-10',
                'requested_by' => $otherCompanyUser->id,
            ], $actor),
            'requested_by',
        );

        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $inspection = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);

        $this->assertValidationField(
            fn () => $service->recordResult($inspection->id, ['result' => 'Maybe'], $actor),
            'result',
        );
    }

    public function test_attach_evidence_rejects_unknown_type_and_closed_project_without_leaving_files(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(QualityInspectionService::class);

        $inspection = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);

        $this->assertValidationField(
            fn () => $service->attachEvidence($inspection->id, 'photo_during', UploadedFile::fake()->image('during.jpg'), $actor),
            'type',
        );
        // assertDirectoryMissing tidak tersedia pada adapter
        // Flysystem versi ini; allFiles kosong membuktikan hal
        // yang sama (tidak ada file/dir documents/ yang lahir).
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, $inspection->fresh()->attachments()->count());

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $this->assertDomainCode(
            fn () => $service->attachEvidence($inspection->id, 'signed_minutes', UploadedFile::fake()->create('ba.pdf'), $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, $inspection->fresh()->attachments()->count());
    }

    public function test_quality_plan_crud_and_item_mismatch(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);

        $otherCompany = Company::factory()->create(['code' => 'OTR']);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id, 'code' => 'SBY']);
        $otherProject = Project::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id, 'code' => 'PRJ002',
        ]);
        $otherItem = $this->rabItem($otherCompany, $otherBranch, $otherProject);

        $service = app(QualityPlanService::class);

        $plan = $service->create([
            'project_id' => $project->id,
            'title' => 'Rencana mutu struktur',
        ], $actor);
        $this->assertSame((int) $project->id, (int) $plan->project_id);
        $this->assertNull($plan->rab_item_id);
        $this->assertSame('Rencana mutu struktur', $plan->title);

        $withItem = $service->create([
            'project_id' => $project->id,
            'rab_item_id' => $item->id,
            'title' => 'Rencana mutu item',
            'notes' => 'Catatan rencana',
        ], $actor);
        $this->assertSame((int) $item->id, (int) $withItem->rab_item_id);

        $this->assertDomainCode(
            fn () => $service->create([
                'project_id' => $project->id,
                'rab_item_id' => $otherItem->id,
                'title' => 'Salah proyek',
            ], $actor),
            'QUALITY_PLAN_RAB_ITEM_NOT_USABLE',
        );

        $this->assertValidationField(
            fn () => $service->create([
                'project_id' => $project->id,
                'title' => '   ',
            ], $actor),
            'title',
        );

        $updated = $service->update($plan->id, [
            'title' => 'Rencana mutu revisi',
            'rab_item_id' => $item->id,
        ], $actor);
        $this->assertSame('Rencana mutu revisi', $updated->title);
        $this->assertSame((int) $item->id, (int) $updated->rab_item_id);

        $this->assertDomainCode(
            fn () => $service->update($plan->id, ['rab_item_id' => $otherItem->id], $actor),
            'QUALITY_PLAN_RAB_ITEM_NOT_USABLE',
        );

        $this->assertValidationField(
            fn () => $service->update($plan->id, ['title' => ''], $actor),
            'title',
        );
    }

    public function test_out_of_scope_actor_cannot_create_or_record(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(QualityInspectionService::class);

        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'BDG']);
        $branchActor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);
        $companyActor = User::factory()->create(['company_id' => Company::factory()->create()->id]);

        foreach ([$branchActor, $companyActor] as $outsideActor) {
            try {
                $service->create([
                    'rab_item_id' => $item->id,
                    'inspection_type' => 'RFI',
                    'inspection_date' => '2026-03-10',
                ], $outsideActor);
                $this->fail('Aktor di luar scope harus AuthorizationException saat create.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $inspection = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);

        try {
            $service->recordResult($inspection->id, ['result' => 'Accepted'], $branchActor);
            $this->fail('Aktor di luar scope harus AuthorizationException saat recordResult.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        $this->assertSame('Draft', $inspection->fresh()->status);
        $this->assertNull($inspection->fresh()->result);

        try {
            app(QualityPlanService::class)->create([
                'project_id' => $project->id,
                'title' => 'Di luar scope',
            ], $companyActor);
            $this->fail('Aktor company lain harus AuthorizationException saat create QualityPlan.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_gate_result_precedence_and_covering(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entryA = $this->progressEntry($company, $branch, $project, $actor, $item);
        $entryB = $this->progressEntry($company, $branch, $project, $actor, $item);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(QualityInspectionService::class);

        // Accepted spesifik entryA tanpa bukti gate-usable: belum memenuhi.
        $accepted = $service->create([
            'rab_item_id' => $item->id,
            'progress_entry_id' => $entryA->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $service->recordResult($accepted->id, ['result' => 'Accepted'], $actor);
        $this->assertNull($service->gateResultForEntry($entryA));
        $this->assertNull($service->gateResultForEntry($entryB));

        // Bukti Draft (bukan Submitted/Approved) juga belum memenuhi.
        $draftOnly = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $attachment = $service->attachEvidence($draftOnly->id, 'other', UploadedFile::fake()->create('bukti.pdf'), $actor);
        $attachment->forceFill(['status' => 'Draft'])->saveQuietly();
        $service->recordResult($draftOnly->id, ['result' => 'Accepted'], $actor);
        $this->assertNull($service->gateResultForEntry($entryB));

        // Accepted spesifik entryA dengan bukti Submitted memenuhi hanya entryA.
        $acceptedWithEvidence = $service->create([
            'rab_item_id' => $item->id,
            'progress_entry_id' => $entryA->id,
            'inspection_type' => 'Checklist',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $service->attachEvidence($acceptedWithEvidence->id, 'signed_minutes', UploadedFile::fake()->create('ba.pdf'), $actor);
        $service->recordResult($acceptedWithEvidence->id, ['result' => 'Accepted'], $actor);
        $this->assertSame('Accepted', $service->gateResultForEntry($entryA));
        $this->assertNull($service->gateResultForEntry($entryB));

        // Rejected covering umum fail-closed: memblokir walau ada Accepted berbukti.
        $rejected = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $service->recordResult($rejected->id, ['result' => 'Rejected'], $actor);
        $this->assertSame('Rejected', $service->gateResultForEntry($entryA));
        $this->assertSame('Rejected', $service->gateResultForEntry($entryB));

        // Conditional saja tidak memenuhi dan tidak memblokir spesifik.
        $item2 = $this->rabItem($company, $branch, $project);
        $entryC = $this->progressEntry($company, $branch, $project, $actor, $item2);
        $conditional = $service->create([
            'rab_item_id' => $item2->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);
        $service->recordResult($conditional->id, ['result' => 'Conditional'], $actor);
        $this->assertNull($service->gateResultForEntry($entryC));
    }

    public function test_update_draft_changes_draft_inspection(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $service = app(QualityInspectionService::class);

        $inspection = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);

        $updated = $service->updateDraft($inspection->id, [
            'rab_item_id' => $item->id,
            'progress_entry_id' => $entry->id,
            'inspection_type' => 'Checklist',
            'inspection_date' => '2026-03-12',
            'notes' => 'Temuan awal',
        ], $actor);

        $this->assertSame('Checklist', $updated->inspection_type);
        $this->assertSame('2026-03-12', $updated->inspection_date->format('Y-m-d'));
        $this->assertSame((int) $entry->id, (int) $updated->progress_entry_id);
        $this->assertSame('Temuan awal', $updated->notes);
        $this->assertSame('Draft', $updated->status);
        $this->assertNull($updated->result);
    }

    public function test_filament_create_quality_inspection_with_signed_minutes_attaches_submitted(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $actor->givePermissionTo([
            'quality.quality-plans.view', 'quality.quality-plans.create', 'quality.quality-plans.update',
            'quality.inspections.view', 'quality.inspections.create', 'quality.inspections.update',
        ]);
        $this->actingAs($actor);

        Livewire::test(CreateQualityInspection::class)
            ->fillForm([
                'rab_item_id' => $item->id,
                'progress_entry_id' => $entry->id,
                'inspection_type' => 'RFI',
                'inspection_date' => '2026-03-10',
                'signed_minutes' => UploadedFile::fake()->create('ba.pdf', 120, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $inspection = QualityInspection::query()->sole();
        $this->assertSame('Draft', $inspection->status);
        $this->assertNull($inspection->result);
        $this->assertSame((int) $entry->id, (int) $inspection->progress_entry_id);

        $attachment = $inspection->attachments()->sole();
        $this->assertSame('signed_minutes', $attachment->type);
        $this->assertSame('Submitted', $attachment->status);
        Storage::disk('s3')->assertExists($attachment->file_path);
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_filament_record_result_action_records_inspection_result(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'quality.inspections.view', 'quality.inspections.create', 'quality.inspections.update',
        ]);
        $this->actingAs($actor);

        $inspection = app(QualityInspectionService::class)->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => '2026-03-10',
        ], $actor);

        Livewire::test(ListQualityInspections::class)
            ->callTableAction('recordResult', $inspection, data: [
                'result' => 'Accepted',
                'notes' => 'Sesuai spesifikasi',
            ])
            ->assertHasNoTableActionErrors();

        $fresh = $inspection->fresh();
        $this->assertSame('Recorded', $fresh->status);
        $this->assertSame('Accepted', $fresh->result);
        $this->assertSame($actor->id, $fresh->inspected_by);
        $this->assertSame('Sesuai spesifikasi', $fresh->notes);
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

    private function inspectionAuditCount(int $inspectionId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', QualityInspection::class)
            ->where('auditable_id', $inspectionId)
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
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $actor];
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
            'volume' => '100.0000', 'requires_qc_inspection' => true,
        ]);
    }

    private function progressEntry(Company $company, Branch $branch, Project $project, User $actor, RabItem $item): ProgressEntry
    {
        // Satu laporan fixture per proyek+tanggal (unique DB
        // daily_reports): dipakai ulang antar entry dalam skenario.
        $report = DailyReport::query()
            ->where('project_id', $project->id)
            ->whereDate('report_date', '2026-03-05')
            ->first()
            ?? DailyReport::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'reported_by' => $actor->id,
                'report_date' => '2026-03-05',
            ]);

        return ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_DRAFT, 'period_volume' => '10.0000',
            'progress_date' => '2026-03-05',
        ]);
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => $status,
        ]);
    }
}
