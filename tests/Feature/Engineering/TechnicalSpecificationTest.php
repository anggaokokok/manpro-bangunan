<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Filament\Resources\Pages\CreateTechnicalSpecification;
use App\Domains\Engineering\Filament\Resources\Pages\ListTechnicalSpecifications;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\TechnicalSpecificationService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TechnicalSpecificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_attach_specification_on_approved_revision_creates_next_draft_without_touching_item(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnApprovedRevision(specification: 'Teks spesifikasi awal.');
        $this->useCompanyContext($actor);
        $service = app(TechnicalSpecificationService::class);

        $first = $service->attachSpecification(
            $item->id, UploadedFile::fake()->create('spec-v1.pdf', 100, 'application/pdf'), $actor, 'Engineering',
        );
        $this->assertSame('technical_specification', $first->type);
        $this->assertSame('Draft', $first->status);
        $this->assertSame(1, $first->revision_number);
        $this->assertSame($item->project_id, $first->project_id);

        $second = $service->attachSpecification(
            $item->id, UploadedFile::fake()->create('spec-v2.pdf', 100, 'application/pdf'), $actor, 'Engineering',
        );
        $this->assertSame(2, $second->revision_number);

        // Isi item beku tidak berubah oleh penambahan attachment.
        $this->assertSame('Teks spesifikasi awal.', $item->fresh()->specification);
        $this->assertSame('Approved', $item->rabRevision->fresh()->status);
    }

    public function test_specification_on_submitted_revision_and_closed_project_is_rejected(): void
    {
        Storage::fake('s3');
        [$submittedItem, $actor] = $this->itemOnRevisionWithStatus('Submitted');
        $this->useCompanyContext($actor);

        try {
            app(TechnicalSpecificationService::class)->attachSpecification(
                $submittedItem->id, UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'), $actor);
            $this->fail('Spesifikasi pada revisi Submitted harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_REVISION_NOT_DRAFT_OR_APPROVED', $e->getMessage());
        }

        [$closedItem, $closedActor] = $this->itemOnClosedProject();
        $this->useCompanyContext($closedActor);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('PROJECT_CLOSED');
        app(TechnicalSpecificationService::class)->attachSpecification(
            $closedItem->id, UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'), $closedActor);
    }

    public function test_replace_specification_supersedes_old_and_approval_tracks_approver(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnApprovedRevision();
        $pm = $this->userWithRole('Project Manager', $item->company_id, $item->branch_id);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('document_attachment', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(TechnicalSpecificationService::class);
        $attachments = app(DocumentAttachmentService::class);

        $old = $service->attachSpecification($item->id, UploadedFile::fake()->create('v1.pdf', 10, 'application/pdf'), $actor);
        $attachments->submit($old->id, $actor->id);

        $new = $service->replaceSpecification($old->id, UploadedFile::fake()->create('v2.pdf', 10, 'application/pdf'), $actor);
        $this->assertSame('Superseded', $old->fresh()->status);
        $this->assertSame($old->id, $new->supersedes_id);
        $this->assertSame(2, $new->revision_number);

        // Approval mengikuti jalur attachment existing (subject_key
        // document_attachment); approver tercatat pada attachment baru.
        $attachments->submit($new->id, $actor->id);
        $request = app(ApprovalService::class)->submit(DocumentAttachment::class, $new->id, 'document_attachment', $actor->id);
        app(ApprovalService::class)->approve($request->id, $pm->id);
        $this->assertSame('Approved', $new->fresh()->status);
        $this->assertSame($pm->id, $new->fresh()->approved_by);

        $this->assertSame(
            [$new->id, $old->id],
            $service->specificationsForItem($item->id, $actor)->pluck('id')->all(),
        );
    }

    public function test_closed_project_is_rejected_before_revision_status_check(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnRevisionWithStatus('Submitted');
        Project::query()->whereKey($item->project_id)->update(['status' => Project::STATUS_CLOSED]);
        $this->useCompanyContext($actor);

        try {
            app(TechnicalSpecificationService::class)->attachSpecification(
                $item->id, UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'), $actor);
            $this->fail('Spesifikasi pada proyek Closed harus ditolak sebagai Closed apa pun status revisinya (C-21).');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_platform_actor_may_attach_specification(): void
    {
        Storage::fake('s3');
        [$item] = $this->itemOnApprovedRevision();
        $platformActor = $this->userWithRole('Direksi', null, null);
        $this->useCompanyContext($platformActor);

        $attachment = app(TechnicalSpecificationService::class)->attachSpecification(
            $item->id, UploadedFile::fake()->create('spec-platform.pdf', 10, 'application/pdf'), $platformActor,
        );

        $this->assertSame('technical_specification', $attachment->type);
        $this->assertSame('Draft', $attachment->status);
        $this->assertSame((int) $item->company_id, (int) $attachment->company_id);
    }

    public function test_archived_item_cannot_receive_new_specification(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnApprovedRevision();
        $item->delete();
        $this->useCompanyContext($actor);

        try {
            app(TechnicalSpecificationService::class)->attachSpecification(
                $item->id, UploadedFile::fake()->create('s.pdf', 10, 'application/pdf'), $actor);
            $this->fail('Spesifikasi untuk item terarsip harus ditolak (penugasan baru anti-arsip).');
        } catch (ModelNotFoundException) {
            // Lookup jalur baru mengecualikan trashed.
        }

        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_replace_draft_specification_is_rejected_before_storing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnApprovedRevision();
        $this->useCompanyContext($actor);
        $service = app(TechnicalSpecificationService::class);
        $draft = $service->attachSpecification($item->id, UploadedFile::fake()->create('v1.pdf', 10, 'application/pdf'), $actor);
        $filesBefore = Storage::disk('s3')->allFiles();

        try {
            $service->replaceSpecification($draft->id, UploadedFile::fake()->create('v2.pdf', 10, 'application/pdf'), $actor);
            $this->fail('Replace spesifikasi Draft harus ditolak sebelum file baru disimpan.');
        } catch (DomainException $e) {
            $this->assertSame('ATTACHMENT_NOT_SUPERSEDABLE', $e->getMessage());
        }

        $this->assertSame($filesBefore, Storage::disk('s3')->allFiles());
        $this->assertSame(1, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
    }

    public function test_specifications_for_item_requires_read_scope(): void
    {
        Storage::fake('s3');
        [$item] = $this->itemOnApprovedRevision();
        $foreignCompany = Company::factory()->create();
        $foreignActor = $this->userWithRole('Engineering', $foreignCompany->id, null);
        $this->useCompanyContext($foreignActor);

        $this->expectException(AuthorizationException::class);
        app(TechnicalSpecificationService::class)->specificationsForItem($item->id, $foreignActor);
    }

    public function test_filament_create_technical_specification_persists_draft_with_client_name(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnApprovedRevision();
        $actor->givePermissionTo(['documents.attachments.manage']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);
        $this->get('/admin/technical-specifications/create')->assertOk();

        Livewire::test(CreateTechnicalSpecification::class)
            ->fillForm([
                'rab_item_id' => $item->id,
                'file' => UploadedFile::fake()->create('spec-livewire.pdf', 100, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $attachment = DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)
            ->where('type', 'technical_specification')
            ->sole();

        $this->assertSame('Draft', $attachment->status);
        $this->assertSame('spec-livewire.pdf', $attachment->original_name);
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_filament_submit_action_submits_draft_without_submit_approval_duplicate(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnApprovedRevision();
        $actor->givePermissionTo(['documents.attachments.manage', 'approvals.requests.submit']);
        $this->useCompanyContext($actor);
        $draft = app(TechnicalSpecificationService::class)->attachSpecification(
            $item->id, UploadedFile::fake()->create('v1.pdf', 10, 'application/pdf'), $actor,
        );
        $this->actingAs($actor);

        Livewire::test(ListTechnicalSpecifications::class)
            ->assertTableActionVisible('submit', $draft)
            ->assertTableActionDoesNotExist('submit_approval')
            ->assertTableActionDoesNotExist('approve')
            ->assertTableActionDoesNotExist('reject')
            ->callTableAction('submit', $draft);

        $this->assertSame('Submitted', $draft->fresh()->status);
    }

    public function test_filament_replace_action_supersedes_submitted_specification(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->itemOnApprovedRevision();
        $actor->givePermissionTo(['documents.attachments.manage']);
        $this->useCompanyContext($actor);
        $service = app(TechnicalSpecificationService::class);
        $old = $service->attachSpecification($item->id, UploadedFile::fake()->create('v1.pdf', 10, 'application/pdf'), $actor);
        app(DocumentAttachmentService::class)->submit($old->id, $actor->id);
        $this->actingAs($actor);

        Livewire::test(ListTechnicalSpecifications::class)
            ->assertTableActionVisible('replace', $old)
            ->callTableAction('replace', $old, [
                'file' => UploadedFile::fake()->create('spec-replacement.pdf', 100, 'application/pdf'),
            ]);

        $replacement = DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)
            ->where('type', 'technical_specification')
            ->where('revision_number', 2)
            ->sole();

        $this->assertSame('Superseded', $old->fresh()->status);
        $this->assertSame('Draft', $replacement->status);
        $this->assertSame($old->id, $replacement->supersedes_id);
        $this->assertSame('spec-replacement.pdf', $replacement->original_name);
        // Temp upload dibersihkan sesudah service selesai: hanya
        // kunci kanonis lama + baru yang tertinggal di disk.
        $this->assertSame(2, count(Storage::disk('s3')->allFiles()));
    }

    /**
     * Fixture brief: company+branch+project+unit, aktor Engineering
     * se-company/se-cabang, revisi berisi item yang di-approve penuh
     * lewat chain RAB bila status akhir Approved (PM lalu Direksi,
     * pola ShopDrawingTest) — status tidak pernah dipalsukan.
     * $status Submitted berhenti sesudah submitForApproval; Draft
     * berhenti sesudah item dibuat.
     *
     * @return array{0: RabItem, 1: User}
     */
    private function itemOnApprovedRevision(?string $specification = null): array
    {
        return $this->itemOnRevisionWithStatus(RabRevision::STATUS_APPROVED, $specification);
    }

    /**
     * @return array{0: RabItem, 1: User}
     */
    private function itemOnRevisionWithStatus(string $status, ?string $specification = null): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'currency_code' => 'IDR',
        ]);
        // Branch eksplisit: Unit berbranchScoped dan hook
        // HasCompanyBranch mengisi branch_id null dari konteks
        // ambient — pada panggilan helper kedua konteks masih
        // menunjuk aktor panggilan pertama sehingga unit menjadi
        // tak kompatibel dengan revisi baru.
        $unit = Unit::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = $this->userWithRole('Engineering', $company->id, $branch->id);
        $pm = $this->userWithRole('Project Manager', $company->id, $branch->id);
        $direksi = $this->userWithRole('Direksi', $company->id, null);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB spesifikasi teknis', $actor);
        $item = $rab->addItem($revision->id, [
            'code' => 'TS-1', 'name' => 'Item spesifikasi teknis', 'specification' => $specification,
            'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);

        if ($status === RabRevision::STATUS_APPROVED) {
            $request = $rab->submitForApproval($revision->id, $actor);
            app(ApprovalService::class)->approve($request->id, $pm->id);
            app(ApprovalService::class)->approve($request->id, $direksi->id, 'disetujui');
            $this->assertSame(RabRevision::STATUS_APPROVED, $revision->fresh()->status);
        } elseif ($status === RabRevision::STATUS_SUBMITTED) {
            $rab->submitForApproval($revision->id, $actor);
            $this->assertSame(RabRevision::STATUS_SUBMITTED, $revision->fresh()->status);
        }

        return [$item->fresh(), $actor];
    }

    /**
     * @return array{0: RabItem, 1: User}
     */
    private function itemOnClosedProject(): array
    {
        [$item, $actor] = $this->itemOnRevisionWithStatus(RabRevision::STATUS_DRAFT);
        Project::query()->whereKey($item->project_id)->update(['status' => Project::STATUS_CLOSED]);

        return [$item->fresh(), $actor];
    }

    private function userWithRole(string $role, ?int $companyId, ?int $branchId): User
    {
        $user = User::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
