<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Filament\Resources\Pages\CreateShopDrawing;
use App\Domains\Engineering\Filament\Resources\Pages\EditShopDrawing;
use App\Domains\Engineering\Filament\Resources\Pages\ListShopDrawings;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ShopDrawingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_submitted_shop_drawing_does_not_satisfy_gate(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(ShopDrawingService::class);

        $attachment = $service->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
            'Engineering',
        );

        $this->assertSame('shop_drawing', $attachment->type);
        $this->assertSame('Submitted', $attachment->status);
        $this->assertSame(1, $attachment->revision_number);
        $this->assertSame($item->project_id, $attachment->project_id);
        $this->assertMatchesRegularExpression('/-ATTACHMENT-\d{4}-000001$/', $attachment->register_number);

        // Submitted belum menembus gate: shop drawing wajib Approved.
        $this->assertFalse($service->gateAllowsWork($item->id));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SHOP_DRAWING_NOT_APPROVED');
        $service->assertWorkAllowed($item->id);
    }

    public function test_approved_shop_drawing_satisfies_gate_and_unflagged_item_always_passes(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $pm = $this->userWithRole('Project Manager', $item->company_id, $item->branch_id);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(ShopDrawingService::class);
        $attachment = $service->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
        );
        $request = ApprovalRequest::query()->where('subject_type', DocumentAttachment::class)
            ->where('subject_id', $attachment->id)->where('subject_key', 'shop_drawing')->first();
        $this->assertNotNull($request);

        app(ApprovalService::class)->approve($request->id, $pm->id);

        $this->assertSame('Approved', $attachment->fresh()->status);
        $this->assertTrue($service->gateAllowsWork($item->id));
        $service->assertWorkAllowed($item->id); // tidak melempar

        // Item tanpa flag: submit shop drawing ditolak, gate selalu lolos.
        $unflagged = $this->unflaggedItemOnSameRevision($item, $actor);
        $this->assertTrue($service->gateAllowsWork($unflagged->id));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SHOP_DRAWING_NOT_REQUIRED');
        $service->submitForApproval($unflagged->id, UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'), $actor);
    }

    public function test_second_pending_shop_drawing_for_same_item_is_rejected_before_storing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(ShopDrawingService::class);
        $service->submitForApproval($item->id, UploadedFile::fake()->create('satu.pdf', 100, 'application/pdf'), $actor);
        $attachmentsBefore = DocumentAttachment::query()->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count();
        $filesBefore = Storage::disk('s3')->allFiles();

        // Restruktur try/catch (C-11 preflight): klaim "sebelum file
        // disimpan" dibuktikan assertion jumlah attachment/file sama
        // sesudah exception, bukan hanya exception-nya.
        try {
            $service->submitForApproval($item->id, UploadedFile::fake()->create('dua.pdf', 100, 'application/pdf'), $actor);
            $this->fail('Pengajuan shop drawing kedua selagi pertama Pending harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('SHOP_DRAWING_ALREADY_PENDING', $e->getMessage());
        }

        $this->assertSame($attachmentsBefore, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
        $this->assertSame($filesBefore, Storage::disk('s3')->allFiles());
    }

    public function test_submit_shop_drawing_on_closed_project_is_rejected_before_storing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        Project::query()->whereKey($item->project_id)->update(['status' => Project::STATUS_CLOSED]);

        try {
            app(ShopDrawingService::class)->submitForApproval(
                $item->id,
                UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
                $actor,
            );
            $this->fail('Submit shop drawing pada proyek Closed harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_cross_company_actor_cannot_submit_shop_drawing_before_storing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $foreignCompany = Company::factory()->create();
        $foreignActor = $this->userWithRole('Engineering', $foreignCompany->id, null);
        $this->useCompanyContext($foreignActor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        try {
            app(ShopDrawingService::class)->submitForApproval(
                $item->id,
                UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
                $foreignActor,
            );
            $this->fail('Submit oleh aktor lintas-company harus ditolak.');
        } catch (AuthorizationException) {
            // Ditolak sebelum file disimpan.
        }

        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_cross_branch_actor_cannot_submit_shop_drawing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $otherBranch = Branch::factory()->create(['company_id' => $item->company_id]);
        $foreignActor = $this->userWithRole('Engineering', $item->company_id, $otherBranch->id);
        $this->useCompanyContext($foreignActor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        try {
            app(ShopDrawingService::class)->submitForApproval(
                $item->id,
                UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
                $foreignActor,
            );
            $this->fail('Submit oleh aktor lintas-cabang harus ditolak (submit strict).');
        } catch (AuthorizationException) {
            // Ditolak sebelum file disimpan.
        }

        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_flagged_item_on_draft_revision_cannot_submit_shop_drawing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision(approved: false);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('RAB_REVISION_NOT_APPROVED');
        app(ShopDrawingService::class)->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
        );
    }

    public function test_archived_item_cannot_receive_new_shop_drawing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $item->delete();
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        try {
            app(ShopDrawingService::class)->submitForApproval(
                $item->id,
                UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
                $actor,
            );
            $this->fail('Pengajuan untuk item terarsip harus ditolak (penugasan baru anti-arsip).');
        } catch (ModelNotFoundException) {
            // Lookup jalur submit mengecualikan trashed.
        }

        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_maker_cannot_approve_own_shop_drawing(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(ShopDrawingService::class);
        $attachment = $service->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
        );
        $request = ApprovalRequest::query()->where('subject_type', DocumentAttachment::class)
            ->where('subject_id', $attachment->id)->where('subject_key', 'shop_drawing')->sole();

        try {
            app(ApprovalService::class)->approve($request->id, $actor->id);
            $this->fail('Maker tidak boleh menyetujui shop drawing-nya sendiri.');
        } catch (DomainException $e) {
            $this->assertSame('SELF_APPROVAL_FORBIDDEN', $e->getMessage());
        }

        $this->assertSame('Submitted', $attachment->fresh()->status);
        $this->assertFalse($service->gateAllowsWork($item->id));
    }

    public function test_rejected_shop_drawing_does_not_satisfy_gate_and_resubmission_does_not_supersede_it(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $pm = $this->userWithRole('Project Manager', $item->company_id, $item->branch_id);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(ShopDrawingService::class);
        $first = $service->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
        );
        $request = ApprovalRequest::query()->where('subject_type', DocumentAttachment::class)
            ->where('subject_id', $first->id)->where('subject_key', 'shop_drawing')->sole();

        app(ApprovalService::class)->reject($request->id, $pm->id, 'Gambar belum sesuai spesifikasi.');

        $this->assertSame('Rejected', $first->fresh()->status);
        $this->assertFalse($service->gateAllowsWork($item->id));

        // Pengajuan baru TIDAK otomatis men-supersede yang lama pada
        // tahap ini: yang ditolak tetap Rejected, yang baru revisi 2.
        $second = $service->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar-revisi.pdf', 120, 'application/pdf'),
            $actor,
        );

        $this->assertSame(2, $second->revision_number);
        $this->assertSame('Rejected', $first->fresh()->status);
        $this->assertNull($second->supersedes_id);
    }

    public function test_shop_drawing_transitions_write_one_audit_row_per_transition(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $pm = $this->userWithRole('Project Manager', $item->company_id, $item->branch_id);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $attachment = app(ShopDrawingService::class)->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
        );

        $this->assertSame(1, $this->attachmentAuditCount($attachment->id, 'created'));
        $this->assertSame(1, $this->attachmentAuditCount($attachment->id, 'submitted'));
        $this->assertSame(0, $this->attachmentAuditCount($attachment->id, 'updated'));

        $request = ApprovalRequest::query()->where('subject_type', DocumentAttachment::class)
            ->where('subject_id', $attachment->id)->where('subject_key', 'shop_drawing')->sole();
        app(ApprovalService::class)->approve($request->id, $pm->id);

        $this->assertSame(1, $this->attachmentAuditCount($attachment->id, 'approved'));
        $this->assertSame(0, $this->attachmentAuditCount($attachment->id, 'updated'));
    }

    public function test_filament_create_shop_drawing_submits_attachment_for_approval(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $actor->givePermissionTo(['documents.attachments.manage']);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $this->actingAs($actor);
        $this->get('/admin/shop-drawings/create')->assertOk();

        Livewire::test(CreateShopDrawing::class)
            ->fillForm([
                'rab_item_id' => $item->id,
                'file' => UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $attachment = DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)
            ->where('type', 'shop_drawing')
            ->sole();

        $this->assertSame('Submitted', $attachment->status);
        $this->assertSame(RabItem::class, $attachment->attachable_type);
        $this->assertDatabaseHas('approval_requests', [
            'subject_type' => DocumentAttachment::class,
            'subject_id' => $attachment->id,
            'subject_key' => 'shop_drawing',
            'submitted_by' => $actor->id,
            'status' => ApprovalRequest::STATUS_PENDING,
        ]);
        // Seluruh rantai submit dibungkus runWith scope item (C-08):
        // request approval ter-scope company/branch item, bukan aktor.
        $request = ApprovalRequest::query()
            ->where('subject_type', DocumentAttachment::class)
            ->where('subject_id', $attachment->id)->sole();
        $this->assertSame((int) $item->company_id, (int) $request->company_id);
        $this->assertSame((int) $item->branch_id, (int) $request->branch_id);
        // File temp FileUpload dibersihkan page: satu-satunya objek
        // di disk s3 adalah kunci kanonis hasil storeFile service.
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_gate_reads_approved_shop_drawing_of_item_archived_after_approval(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $pm = $this->userWithRole('Project Manager', $item->company_id, $item->branch_id);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(ShopDrawingService::class);
        $attachment = $service->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
        );
        $request = ApprovalRequest::query()->where('subject_type', DocumentAttachment::class)
            ->where('subject_id', $attachment->id)->where('subject_key', 'shop_drawing')->sole();
        app(ApprovalService::class)->approve($request->id, $pm->id);

        // Pengecualian trashed hanya untuk jalur create/submit baru:
        // gate atas item yang kemudian terarsip tetap membaca
        // shop drawing Approved yang sudah ada.
        $item->delete();

        $this->assertTrue($service->gateAllowsWork($item->id));
        $service->assertWorkAllowed($item->id);
    }

    public function test_filament_edit_shop_drawing_only_changes_issuer(): void
    {
        Storage::fake('s3');
        [$item, $actor] = $this->flaggedItemOnApprovedRevision();
        $actor->givePermissionTo(['documents.attachments.manage']);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('shop_drawing', $item->company_id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $attachment = app(ShopDrawingService::class)->submitForApproval(
            $item->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
            'Engineering',
        );
        $this->actingAs($actor);

        Livewire::test(ListShopDrawings::class)
            ->assertSee('Submitted');

        Livewire::test(EditShopDrawing::class, ['record' => $attachment->getRouteKey()])
            ->fillForm(['issuer' => 'Engineering Revisi'])
            ->call('save')
            ->assertHasNoFormErrors();

        $attachment->refresh();
        $this->assertSame('Engineering Revisi', $attachment->issuer);
        // Identitas bukti dan status tidak berubah dari form edit.
        $this->assertSame('Submitted', $attachment->status);
        $this->assertSame(RabItem::class, $attachment->attachable_type);
        $this->assertSame((int) $item->id, (int) $attachment->attachable_id);
        $this->assertSame('shop_drawing', $attachment->type);
    }

    /**
     * Fixture brief: company+branch+project+unit, aktor Engineering
     * se-company/se-cabang, revisi berisi item berflag
     * requires_shop_drawing=true yang di-approve penuh lewat chain
     * RAB (PM lalu Direksi, pola RabApprovalTest) — status tidak
     * pernah dipalsukan. $approved=false membiarkan revisi Draft
     * untuk pin RAB_REVISION_NOT_APPROVED.
     *
     * @return array{0: RabItem, 1: User}
     */
    private function flaggedItemOnApprovedRevision(bool $approved = true): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'currency_code' => 'IDR',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $actor = $this->userWithRole('Engineering', $company->id, $branch->id);
        $pm = $this->userWithRole('Project Manager', $company->id, $branch->id);
        $direksi = $this->userWithRole('Direksi', $company->id, null);
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB shop drawing', $actor);
        $item = $rab->addItem($revision->id, [
            'code' => 'SD-1', 'name' => 'Item berflag shop drawing', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
            'requires_shop_drawing' => true,
        ], $actor);

        if ($approved) {
            $request = $rab->submitForApproval($revision->id, $actor);
            app(ApprovalService::class)->approve($request->id, $pm->id);
            app(ApprovalService::class)->approve($request->id, $direksi->id, 'disetujui');
            $this->assertSame(RabRevision::STATUS_APPROVED, $revision->fresh()->status);
            $this->assertTrue($item->fresh()->requires_shop_drawing);
        }

        return [$item->fresh(), $actor];
    }

    /**
     * Item tanpa flag pada revisi yang sama. Revisi Approved sudah
     * beku bagi RabRevisionService, jadi baris dibuat lewat factory
     * (pola RabApprovalTest untuk revisi lama) — gate/submit hanya
     * membaca flag-nya.
     */
    private function unflaggedItemOnSameRevision(RabItem $item, User $actor): RabItem
    {
        return RabItem::factory()->create([
            'company_id' => $item->company_id,
            'branch_id' => $item->branch_id,
            'project_id' => $item->project_id,
            'rab_revision_id' => $item->rab_revision_id,
            'unit_id' => $item->unit_id,
            'code' => 'SD-2',
            'name' => 'Item tanpa flag',
            'volume' => '1.0000',
            'unit_price' => '100000.00',
            'currency_code' => 'IDR',
            'requires_shop_drawing' => false,
        ]);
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

    private function attachmentAuditCount(int $attachmentId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', DocumentAttachment::class)
            ->where('auditable_id', $attachmentId)
            ->where('event', $event)
            ->count();
    }
}
