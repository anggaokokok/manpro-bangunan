<?php

namespace Tests\Feature\Documents;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Exceptions\InvalidDocumentAttachmentStatusException;
use App\Domains\Documents\Filament\Resources\Pages\CreateDocumentAttachment;
use App\Domains\Documents\Filament\Resources\Pages\EditDocumentAttachment;
use App\Domains\Documents\Filament\Resources\Pages\ListDocumentAttachments;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Support\MissingCompanyContextException;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_attach_creates_draft_with_next_revision_and_register_number(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $uploader = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($uploader);
        $service = app(DocumentAttachmentService::class);

        $key = $service->storeFile(UploadedFile::fake()->image('foto.jpg'), $company->id);
        $this->assertMatchesRegularExpression('#^documents/'.$company->id.'/\d{4}/\d{2}/[0-9a-f-]+\.jpg$#', $key);
        Storage::disk('s3')->assertExists($key);

        $first = $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh');
        $second = $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh');

        $this->assertSame('Draft', $first->status);
        $this->assertSame(1, $first->revision_number);
        $this->assertSame(2, $second->revision_number);
        $this->assertSame($uploader->id, $first->uploaded_by);
        $this->assertMatchesRegularExpression('/^KNS-HQ-PRJ-ATTACHMENT-\d{4}-00000[12]$/', $first->register_number);
        $this->assertSame('KNS-HQ-PRJ-ATTACHMENT-'.now()->year.'-000002', $second->register_number);
    }

    public function test_superseded_attachment_does_not_satisfy_gate(): void
    {
        $service = app(DocumentAttachmentService::class);
        $draft = DocumentAttachment::factory()->create(['status' => 'Draft']);
        $submitted = DocumentAttachment::factory()->create(['status' => 'Submitted']);
        $approved = DocumentAttachment::factory()->create(['status' => 'Approved']);
        $rejected = DocumentAttachment::factory()->create(['status' => 'Rejected']);
        $superseded = DocumentAttachment::factory()->create(['status' => 'Superseded']);

        $this->assertFalse($service->satisfiesGate($draft));
        $this->assertTrue($service->satisfiesGate($submitted));
        $this->assertTrue($service->satisfiesGate($approved));
        $this->assertFalse($service->satisfiesGate($rejected));
        $this->assertFalse($service->satisfiesGate($superseded));

        // Factory membuat attachable (Company) unik per baris, jadi usableForGate per pasangan
        // attachment di atas hanya bisa dipengaruhi status attachment itu sendiri:
        $this->assertFalse($service->usableForGate($draft->attachable_type, $draft->attachable_id, $draft->type));
        $this->assertTrue($service->usableForGate($submitted->attachable_type, $submitted->attachable_id, $submitted->type));
        $this->assertFalse($service->usableForGate($superseded->attachable_type, $superseded->attachable_id, $superseded->type));
    }

    public function test_supersede_links_new_revision_and_flips_old_status(): void
    {
        $service = app(DocumentAttachmentService::class);
        $old = DocumentAttachment::factory()->create(['status' => 'Approved', 'revision_number' => 1]);
        $new = DocumentAttachment::factory()->create([
            'attachable_type' => $old->attachable_type, 'attachable_id' => $old->attachable_id,
            'type' => $old->type, 'status' => 'Draft', 'revision_number' => 2,
            'company_id' => $old->company_id,
        ]);
        $actor = User::factory()->create(['company_id' => $old->company_id]);
        // Paket E: transisi service memeriksa aktor CompanyContext.
        $this->useCompanyContext($actor);

        $result = $service->supersede($old->id, $new->id, $actor->id);

        $this->assertSame('Superseded', $old->fresh()->status);
        $this->assertSame($old->id, $result->supersedes_id);
        // Sekarang hanya ada $old (Superseded) dan $new (Draft) pada pasangan attachable+type ini:
        $this->assertFalse($service->usableForGate($old->attachable_type, $old->attachable_id, $old->type));
    }

    public function test_invalid_attachment_type_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(DocumentAttachmentService::class)->attach('App\\Domains\\Master\\Models\\Company', 1, 'type-ngawur', 'documents/x.jpg', 1);
    }

    public function test_attach_without_company_context_throws_missing_company_context_exception(): void
    {
        $this->expectException(MissingCompanyContextException::class);
        app(DocumentAttachmentService::class)->attach(Company::class, 1, 'other', 'documents/x.jpg', 1);
    }

    public function test_mark_approved_from_draft_throws_not_approvable_with_stable_code(): void
    {
        $draft = DocumentAttachment::factory()->create(['status' => 'Draft']);
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);

        try {
            app(DocumentAttachmentService::class)->markApproved($draft->id, $actor->id);
            $this->fail('markApproved dari Draft harus melempar InvalidDocumentAttachmentStatusException.');
        } catch (InvalidDocumentAttachmentStatusException $e) {
            $this->assertSame(InvalidDocumentAttachmentStatusException::CODE_NOT_APPROVABLE, $e->getMessage());
            $this->assertSame('ATTACHMENT_NOT_APPROVABLE', $e->errorCode());
            $this->assertSame('ATTACHMENT_NOT_APPROVABLE', $e->getCode());
            $this->assertInstanceOf(DomainException::class, $e);
        }

        $this->assertSame('Draft', $draft->fresh()->status);
    }

    public function test_reject_requires_reason_and_only_from_submitted_with_stable_code(): void
    {
        $service = app(DocumentAttachmentService::class);
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);
        $submitted = DocumentAttachment::factory()->create(['status' => 'Submitted']);
        $draft = DocumentAttachment::factory()->create(['status' => 'Draft']);

        try {
            $service->reject($submitted->id, $actor->id, '   ');
            $this->fail('reject dengan alasan kosong harus ValidationException.');
        } catch (ValidationException) {
            $this->assertSame('Submitted', $submitted->fresh()->status);
        }

        try {
            $service->reject($draft->id, $actor->id, 'berkas tidak terbaca');
            $this->fail('reject dari Draft harus ATTACHMENT_NOT_REJECTABLE.');
        } catch (InvalidDocumentAttachmentStatusException $e) {
            $this->assertSame('ATTACHMENT_NOT_REJECTABLE', $e->getMessage());
            $this->assertSame('ATTACHMENT_NOT_REJECTABLE', $e->errorCode());
        }

        $rejected = $service->reject($submitted->id, $actor->id, 'berkas tidak terbaca');

        $this->assertSame('Rejected', $rejected->status);
        $this->assertSame('berkas tidak terbaca', $rejected->rejection_reason);

        $rows = AuditLog::query()
            ->where('auditable_type', DocumentAttachment::class)
            ->where('auditable_id', $submitted->id);

        $this->assertSame(1, (clone $rows)->where('event', 'rejected')->count());
        $this->assertSame(0, (clone $rows)->where('event', 'updated')->count());
    }

    public function test_submit_and_approve_write_single_domain_audit_rows_without_generic_updated(): void
    {
        $service = app(DocumentAttachmentService::class);
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);
        $draft = DocumentAttachment::factory()->create(['status' => 'Draft']);

        $submitted = $service->submit($draft->id, $actor->id);

        $this->assertSame('Submitted', $submitted->status);
        $this->assertNotNull($submitted->submitted_at);

        $approved = $service->markApproved($draft->id, $actor->id);

        $this->assertSame('Approved', $approved->status);
        $this->assertSame($actor->id, $approved->approved_by);
        $this->assertNotNull($approved->approved_at);

        $rows = AuditLog::query()
            ->where('auditable_type', DocumentAttachment::class)
            ->where('auditable_id', $draft->id);

        $this->assertSame(1, (clone $rows)->where('event', 'submitted')->count());
        $this->assertSame(1, (clone $rows)->where('event', 'approved')->count());
        // Prinsip satu baris per perubahan bisnis: tidak ada baris generik kedua.
        $this->assertSame(0, (clone $rows)->where('event', 'updated')->count());

        try {
            $service->submit($draft->id, $actor->id);
            $this->fail('submit dari Approved harus ATTACHMENT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('ATTACHMENT_NOT_DRAFT', $e->getMessage());
        }
    }

    public function test_supersede_rejects_non_supersedable_old_and_mismatched_new(): void
    {
        $service = app(DocumentAttachmentService::class);
        $actor = User::factory()->create();
        $this->useCompanyContext($actor);

        $draftOld = DocumentAttachment::factory()->create(['status' => 'Draft', 'revision_number' => 1]);
        $draftNew = DocumentAttachment::factory()->create([
            'attachable_type' => $draftOld->attachable_type,
            'attachable_id' => $draftOld->attachable_id,
            'type' => $draftOld->type,
            'status' => 'Draft',
            'revision_number' => 2,
            'company_id' => $draftOld->company_id,
        ]);

        try {
            $service->supersede($draftOld->id, $draftNew->id, $actor->id);
            $this->fail('supersede dari Draft harus ATTACHMENT_NOT_SUPERSEDABLE.');
        } catch (DomainException $e) {
            $this->assertSame('ATTACHMENT_NOT_SUPERSEDABLE', $e->getMessage());
        }

        $approvedOld = DocumentAttachment::factory()->create(['status' => 'Approved', 'revision_number' => 1]);
        $mismatchedNew = DocumentAttachment::factory()->create([
            'attachable_type' => $approvedOld->attachable_type,
            'attachable_id' => $approvedOld->attachable_id,
            'type' => 'lab_result',
            'status' => 'Draft',
            'revision_number' => 2,
            'company_id' => $approvedOld->company_id,
        ]);

        try {
            $service->supersede($approvedOld->id, $mismatchedNew->id, $actor->id);
            $this->fail('supersede dengan type berbeda harus ATTACHMENT_MISMATCH.');
        } catch (DomainException $e) {
            $this->assertSame('ATTACHMENT_MISMATCH', $e->getMessage());
        }

        $this->assertSame('Approved', $approvedOld->fresh()->status);
    }

    public function test_transition_audit_rows_are_scoped_to_attachment_company_and_branch(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $draft = DocumentAttachment::factory()->create([
            'status' => 'Draft',
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);

        // Konteks pemanggil level-company (branch null) berbeda dari
        // scope subjek branch-spesifik: baris audit manual wajib tetap
        // ter-scope company/branch subjek (pointer Task 4) dan beraktor
        // eksplisit, bukan konteks pemanggil. (Paket E kini menolak
        // submit tanpa aktor konteks sama sekali — diuji terpisah di
        // test_actor_from_another_company... di bawah.)
        $caller = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $this->useCompanyContext($caller);

        app(DocumentAttachmentService::class)->submit($draft->id, $actor->id);

        $row = AuditLog::query()
            ->where('auditable_type', DocumentAttachment::class)
            ->where('auditable_id', $draft->id)
            ->where('event', 'submitted')
            ->firstOrFail();

        $this->assertSame($company->id, $row->company_id);
        $this->assertSame($branch->id, $row->branch_id);
        $this->assertSame($actor->id, $row->actor_id);
    }

    public function test_actor_from_another_company_is_rejected_on_direct_submit_and_supersede_but_same_company_passes(): void
    {
        // Paket E: scope aktor diperiksa di DocumentAttachmentService
        // sendiri, bukan hanya di policy/ApprovalService — pemanggilan
        // service langsung oleh aktor company lain wajib ditolak.
        $service = app(DocumentAttachmentService::class);
        $company = Company::factory()->create();
        $draft = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'status' => 'Draft',
        ]);
        $old = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => null,
            'attachable_type' => $draft->attachable_type, 'attachable_id' => $draft->attachable_id,
            'type' => $draft->type, 'status' => 'Approved', 'revision_number' => 2,
        ]);

        $foreignCompany = Company::factory()->create();
        $foreign = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => null]);
        $this->useCompanyContext($foreign);

        try {
            $service->submit($draft->id, $foreign->id);
            $this->fail('submit oleh aktor company lain harus AuthorizationException.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('Draft', $draft->fresh()->status);
        }

        try {
            $service->supersede($old->id, $draft->id, $foreign->id);
            $this->fail('supersede oleh aktor company lain harus AuthorizationException.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('Approved', $old->fresh()->status);
        }

        // Aktor se-company lolos pada jalur service langsung yang sama.
        $insider = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $this->useCompanyContext($insider);

        // Konteks se-company tidak boleh dipakai mencatat actorId
        // company lain (actor_id audit/approved_by tetap ter-scope).
        try {
            $service->submit($draft->id, $foreign->id);
            $this->fail('submit dengan actorId company lain harus AuthorizationException walau konteks se-company.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('Draft', $draft->fresh()->status);
        }

        $submitted = $service->submit($draft->id, $insider->id);
        $this->assertSame('Submitted', $submitted->status);
    }

    public function test_direct_transition_without_context_actor_is_rejected(): void
    {
        $service = app(DocumentAttachmentService::class);
        $draft = DocumentAttachment::factory()->create(['status' => 'Draft']);
        $actor = User::factory()->create(['company_id' => $draft->company_id]);

        // Tanpa aktor konteks (konteks kosong, tidak ada auth user):
        // aksi user-facing di service wajib ditolak.
        app(\App\Domains\Platform\Support\CompanyContext::class)->set(null, null, null);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->submit($draft->id, $actor->id);
    }

    public function test_revision_tuple_is_unique_per_attachable_and_type(): void
    {
        $first = DocumentAttachment::factory()->create(['revision_number' => 1]);

        $this->expectException(QueryException::class);
        DocumentAttachment::factory()->create([
            'attachable_type' => $first->attachable_type,
            'attachable_id' => $first->attachable_id,
            'type' => $first->type,
            'revision_number' => 1,
        ]);
    }

    public function test_filament_submit_action_and_approval_submission_call_services_for_permitted_actor_within_scope(): void
    {
        // P-17 (Task 8): tidak ada lagi aksi Approve/Reject langsung di
        // resource lampiran. Submit lampiran (Draft -> Submitted)
        // tetap lewat DocumentAttachmentService; keputusan akhir
        // hanya lewat ApprovalService dari inbox (dibuktikan di
        // ApprovalEngineTest). Resource lampiran hanya mengajukan.
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');

        $company = Company::factory()->create();
        $draft = DocumentAttachment::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'status' => 'Draft',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $actor->givePermissionTo('approvals.requests.submit');
        $this->actingAs($actor);

        app(ApprovalConfigService::class)
            ->seedDefault('document_attachment', $company->id, [
                ['role' => 'Project Manager', 'label' => 'Project Manager'],
                ['role' => 'Direksi', 'label' => 'Direksi'],
            ]);

        Livewire::test(ListDocumentAttachments::class)
            ->assertTableActionVisible('submit', $draft)
            ->callTableAction('submit', $draft);

        $this->assertSame('Submitted', $draft->fresh()->status);

        Livewire::test(ListDocumentAttachments::class)
            ->assertTableActionDoesNotExist('approve')
            ->assertTableActionDoesNotExist('reject')
            ->assertTableActionVisible('submit_approval', $draft)
            ->callTableAction('submit_approval', $draft);

        // Pengajuan tercatat, lampiran tetap Submitted sampai rantai
        // diputus lewat ApprovalService dari inbox.
        $this->assertSame('Submitted', $draft->fresh()->status);
        $this->assertDatabaseHas('approval_requests', [
            'company_id' => $company->id,
            'subject_type' => DocumentAttachment::class,
            'subject_id' => $draft->id,
            'subject_key' => 'document_attachment',
            'submitted_by' => $actor->id,
            'status' => 'Pending',
        ]);
        $this->assertSame(2, ApprovalRequest::query()
            ->where('subject_id', $draft->id)
            ->sole()
            ->steps()
            ->count());
    }

    public function test_filament_submit_approval_action_is_hidden_without_submit_permission(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $submitted = DocumentAttachment::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'status' => 'Submitted',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        // Tanpa approvals.requests.submit pengajuan tidak ditawarkan;
        // aksi keputusan langsung memang tidak ada sama sekali.
        Livewire::test(ListDocumentAttachments::class)
            ->assertTableActionHidden('submit_approval', $submitted)
            ->assertTableActionDoesNotExist('approve')
            ->assertTableActionDoesNotExist('reject');

        $this->assertSame('Submitted', $submitted->fresh()->status);
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_filament_create_page_attaches_uploaded_file_as_draft_for_bound_actor(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');

        $company = Company::factory()->create(['code' => 'KNS']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        Livewire::test(CreateDocumentAttachment::class)
            ->fillForm([
                'attachable_type' => Company::class,
                'attachable_id' => $company->id,
                'type' => 'other',
                'title' => 'Bukti contoh',
                'issuer' => 'PT Contoh',
                'file' => UploadedFile::fake()->image('bukti.jpg'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $attachment = DocumentAttachment::query()->sole();

        $this->assertSame('Draft', $attachment->status);
        $this->assertSame($actor->id, (int) $attachment->uploaded_by);
        $this->assertSame($company->id, (int) $attachment->company_id);
        $this->assertSame(1, (int) $attachment->revision_number);
        $this->assertNotNull($attachment->register_number);
        // Ruling follow-up T7: jalur UI wajib memakai storeFile kanonis
        // yang sama — file_path terpersist persis format kunci storeFile,
        // bukan string-path mentah hasil simpanan FileUpload Filament.
        $this->assertMatchesRegularExpression('#^documents/'.$company->id.'/\d{4}/\d{2}/[0-9a-f-]+\.[a-z0-9]+$#', $attachment->file_path);
        Storage::disk('s3')->assertExists($attachment->file_path);
        // File temp mentah Filament tidak tertinggal: satu-satunya objek
        // di disk s3 adalah kunci kanonis hasil storeFile.
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_filament_create_with_empty_required_fields_is_validation_error_and_creates_no_row(): void
    {
        // Paket G: submit gagal validasi lewat UI — field wajib kosong
        // menjadi validation error dan tidak ada baris lampiran tercipta.
        // (Sukses submit UI dibuktikan test_filament_create_page_* di atas.)
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');

        $company = Company::factory()->create(['code' => 'KNS']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        Livewire::test(CreateDocumentAttachment::class)
            ->fillForm([
                'title' => 'Tanpa berkas dan attachable',
            ])
            ->call('create')
            ->assertHasFormErrors(['attachable_id', 'file']);

        $this->assertDatabaseCount('document_attachments', 0);
    }

    public function test_filament_edit_by_branch_bound_actor_keeps_company_level_scope_on_branch_null_attachment(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'title' => 'Judul lama',
            'status' => 'Draft',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        // Baris level-company (branch null) sah terlihat/diedit aktor
        // terikat cabang (policy withinScope), tetapi edit tidak boleh
        // mempersempit scope-nya hanya karena aktor punya cabang.
        $this->assertTrue($actor->can('update', $attachment));

        Livewire::test(EditDocumentAttachment::class, ['record' => $attachment->getRouteKey()])
            ->fillForm(['title' => 'Judul baru'])
            ->call('save')
            ->assertHasNoFormErrors();

        $attachment->refresh();

        $this->assertSame('Judul baru', $attachment->title);
        $this->assertNull($attachment->branch_id);
        $this->assertSame($company->id, (int) $attachment->company_id);
    }

    public function test_attach_with_closed_project_target_is_rejected_without_row_or_number(): void
    {
        // Backstop service (final review Tahap 3): attach() langsung
        // dengan projectId proyek Closed wajib ditolak
        // DomainException PROJECT_CLOSED sebelum alokasi nomor,
        // walau pemanggil melewati halaman create generik.
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_CLOSED,
        ]);
        $uploader = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $this->useCompanyContext($uploader);
        $service = app(DocumentAttachmentService::class);
        $key = $service->storeFile(UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'), $company->id);

        try {
            $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh', null, null, $closedProject->id);
            $this->fail('attach() ke proyek Closed harus melempar DomainException PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertDatabaseCount('document_attachments', 0);
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'ATTACHMENT')->count());
    }

    public function test_attach_with_cross_company_or_archived_project_target_is_rejected_without_row_or_number(): void
    {
        // Backstop service: proyek lintas-company dan proyek
        // terarsip sama-sama referensi tak valid -> ValidationException
        // field project_id (pola field type pada attach()), tanpa
        // baris dan tanpa nomor terbakar. projectId null tetap
        // perilaku lama: attachment tanpa proyek berhasil dibuat.
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $otherCompany = Company::factory()->create(['code' => 'LAIN']);
        $foreignProject = Project::factory()->create([
            'company_id' => $otherCompany->id, 'status' => Project::STATUS_ACTIVE,
        ]);
        $archivedProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_ACTIVE,
        ]);
        $archivedProject->delete();
        $uploader = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $this->useCompanyContext($uploader);
        $service = app(DocumentAttachmentService::class);
        $key = $service->storeFile(UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'), $company->id);

        foreach ([$foreignProject->id, $archivedProject->id] as $invalidProjectId) {
            try {
                $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh', null, null, $invalidProjectId);
                $this->fail('attach() ke proyek lintas-company/terarsip harus ditolak ValidationException project_id.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('project_id', $e->errors());
            }
        }

        $this->assertDatabaseCount('document_attachments', 0);
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'ATTACHMENT')->count());

        $withoutProject = $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh');
        $this->assertNull($withoutProject->project_id);
    }

    public function test_filament_create_with_closed_project_target_is_rejected_without_row_file_or_number(): void
    {
        // Create generik ke proyek Closed: validation error field
        // project_id dari guard halaman SEBELUM storeFile — 0 baris
        // baru, disk s3 kosong (tanpa kunci kanonis maupun temp),
        // dan 0 IssuedDocumentNumber baru untuk tipe ATTACHMENT.
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_CLOSED,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        Livewire::test(CreateDocumentAttachment::class)
            ->fillForm([
                'attachable_type' => Company::class,
                'attachable_id' => $company->id,
                'type' => 'other',
                'title' => 'Bukti proyek tertutup',
                'project_id' => $closedProject->id,
                'file' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasFormErrors(['project_id']);

        $this->assertDatabaseCount('document_attachments', 0);
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'ATTACHMENT')->count());
    }

    public function test_filament_create_with_cross_company_or_archived_project_target_is_rejected_without_row_file_or_number(): void
    {
        // Create generik ke proyek lintas-company lalu terarsip:
        // keduanya validation error field project_id dengan bukti
        // fail-closed yang sama (0 baris, disk kosong, 0 nomor baru).
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $otherCompany = Company::factory()->create(['code' => 'LAIN']);
        $foreignProject = Project::factory()->create([
            'company_id' => $otherCompany->id, 'status' => Project::STATUS_ACTIVE,
        ]);
        $archivedProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_ACTIVE,
        ]);
        $archivedProject->delete();
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        foreach ([$foreignProject->id, $archivedProject->id] as $invalidProjectId) {
            Livewire::test(CreateDocumentAttachment::class)
                ->fillForm([
                    'attachable_type' => Company::class,
                    'attachable_id' => $company->id,
                    'type' => 'other',
                    'title' => 'Bukti proyek tak valid',
                    'project_id' => $invalidProjectId,
                    'file' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
                ])
                ->call('create')
                ->assertHasFormErrors(['project_id']);
        }

        $this->assertDatabaseCount('document_attachments', 0);
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'ATTACHMENT')->count());
    }

    public function test_filament_edit_with_tampered_project_id_keeps_original_target(): void
    {
        // Edit generik: payload project_id yang ditamper (di sini ke
        // proyek Closed) dibuang mutateFormDataBeforeSave — simpan
        // tetap terjadi untuk field lain, target tersimpan tetap
        // proyek asal yang terbuka.
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $openProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_ACTIVE,
        ]);
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_CLOSED,
        ]);
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'project_id' => $openProject->id,
            'title' => 'Judul lama',
            'status' => 'Draft',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        Livewire::test(EditDocumentAttachment::class, ['record' => $attachment->getRouteKey()])
            ->fillForm([
                'title' => 'Judul baru',
                'project_id' => $closedProject->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $attachment->refresh();

        $this->assertSame('Judul baru', $attachment->title);
        $this->assertSame($openProject->id, (int) $attachment->project_id);
    }
}
