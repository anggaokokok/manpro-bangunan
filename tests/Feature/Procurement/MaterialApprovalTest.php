<?php

namespace Tests\Feature\Procurement;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Procurement\Filament\Resources\Pages\CreateMaterialApproval;
use App\Domains\Procurement\Filament\Resources\Pages\ViewMaterialApproval;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use App\Domains\Procurement\Services\MaterialApprovalService;
use App\Domains\Procurement\Services\PurchaseRequestService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class MaterialApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_certificate_attach_and_approval_lifecycle_marks_submittal_approved(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        $pm = $this->userWithRole('Project Manager', $company->id, $branch->id);
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        $ma = app(MaterialApprovalService::class)->create([
            'project_id' => $project->id, 'material_id' => $material->id,
        ], $site);
        $this->assertSame('Draft', $ma->status);
        $this->assertSame((int) $company->id, (int) $ma->company_id);
        $this->assertSame((int) $branch->id, (int) $ma->branch_id);

        // Submit tanpa sertifikat: ditolak sebelum approval dibuat.
        try {
            app(MaterialApprovalService::class)->submitForApproval($ma->id, $site);
            $this->fail('Submit tanpa sertifikat harus MATERIAL_CERTIFICATE_REQUIRED.');
        } catch (DomainException $e) {
            $this->assertSame('MATERIAL_CERTIFICATE_REQUIRED', $e->getMessage());
        }
        $this->assertSame('Draft', $ma->fresh()->status);
        $this->assertSame(0, ApprovalRequest::query()
            ->where('subject_type', MaterialApproval::class)
            ->where('subject_id', $ma->id)
            ->count());

        $cert = app(MaterialApprovalService::class)->attachCertificate(
            $ma->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $site, 'Pabrik Contoh');
        $this->assertSame('material_certificate', $cert->type);
        $this->assertSame(MaterialApproval::class, $cert->attachable_type);
        $this->assertSame('Submitted', $cert->status);
        $this->assertSame('Pabrik Contoh', $cert->issuer);

        $request = app(MaterialApprovalService::class)->submitForApproval($ma->id, $site);
        $this->assertSame('material_approval', $request->subject_key);
        $this->assertSame(MaterialApproval::class, $request->subject_type);
        $this->assertSame('Submitted', $ma->fresh()->status);

        app(ApprovalService::class)->approve($request->id, $pm->id);
        $this->assertSame('Approved', $ma->fresh()->status);
        $this->assertSame($pm->id, $ma->fresh()->approved_by);
        $this->assertNotNull($ma->fresh()->approved_at);
        $this->assertNull($ma->fresh()->rejection_reason);
        $this->assertTrue(app(MaterialApprovalService::class)->existsApprovedFor(
            $material->id, $project->id, null, null));

        // Satu baris audit manual per transisi submittal; observer
        // generik ditekan pada perubahan yang sama.
        $this->assertSame(1, $this->materialApprovalAuditCount($ma->id, 'submitted'));
        $this->assertSame(1, $this->materialApprovalAuditCount($ma->id, 'approved'));
        $this->assertSame(0, $this->materialApprovalAuditCount($ma->id, 'updated'));
    }

    public function test_maker_cannot_approve_own_material_approval_and_rejection_is_recorded(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        // Maker sekaligus berperan PM pada setup ini.
        $makerPm = $this->userWithRole('Project Manager', $company->id, $branch->id);
        $checker = $this->userWithRole('Project Manager', $company->id, $branch->id);
        $this->useCompanyContext($makerPm);
        app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        $service = app(MaterialApprovalService::class);
        $ma = $service->create([
            'project_id' => $project->id, 'material_id' => $material->id,
        ], $makerPm);
        $service->attachCertificate(
            $ma->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $makerPm);
        $request = $service->submitForApproval($ma->id, $makerPm);

        // Approve atas nama maker ditolak ApprovalService existing.
        try {
            app(ApprovalService::class)->approve($request->id, $makerPm->id);
            $this->fail('Maker tidak boleh approve submittal sendiri.');
        } catch (DomainException $e) {
            $this->assertSame('SELF_APPROVAL_FORBIDDEN', $e->getMessage());
        }
        $this->assertSame('Submitted', $ma->fresh()->status);

        // PM lain menolak dengan alasan: status + rejection_reason tercatat.
        app(ApprovalService::class)->reject($request->id, $checker->id, 'Sertifikat kedaluwarsa.');
        $fresh = $ma->fresh();
        $this->assertSame('Rejected', $fresh->status);
        $this->assertSame('Sertifikat kedaluwarsa.', $fresh->rejection_reason);
        $this->assertSame(1, $this->materialApprovalAuditCount($ma->id, 'rejected'));

        // Submit ulang dari Rejected membuat ApprovalRequest baru dan
        // dapat di-approve checker lain.
        $secondRequest = $service->submitForApproval($ma->id, $makerPm);
        $this->assertNotSame($request->id, $secondRequest->id);
        $this->assertSame('material_approval', $secondRequest->subject_key);
        $this->assertSame('Submitted', $ma->fresh()->status);

        app(ApprovalService::class)->approve($secondRequest->id, $checker->id);
        $fresh = $ma->fresh();
        $this->assertSame('Approved', $fresh->status);
        $this->assertSame($checker->id, $fresh->approved_by);
        $this->assertNull($fresh->rejection_reason);
    }

    public function test_gate_matching_specificity(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        $pm = $this->userWithRole('Project Manager', $company->id, $branch->id);
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(MaterialApprovalService::class);

        $rabItemA = $this->rabItemForProject($project, $company, $branch, $unit);
        $rabItemB = $this->rabItemForProject($project, $company, $branch, $unit);

        // Approval umum (rab null, baris MRQ null) menaungi panggilan
        // ber-rab maupun ber-baris-MRQ untuk material yang sama.
        $general = $this->approvedApproval($service, $material, $project, $site, $pm);
        $this->assertTrue($service->existsApprovedFor($material->id, $project->id, null, null));
        $this->assertTrue($service->existsApprovedFor($material->id, $project->id, $rabItemA->id, null));
        $generalLine = $this->submittedMrqLine($material, $project, $site);
        $this->assertTrue($service->existsApprovedFor($material->id, $project->id, null, $generalLine->id));

        // Approval spesifik RabItem A tidak menaungi panggilan RabItem B
        // maupun panggilan tanpa rab (material terpisah agar approval
        // umum di atas tidak ikut menaungi).
        $specificMaterial = $this->materialFor($company, $branch, $unit);
        $this->approvedApproval($service, $specificMaterial, $project, $site, $pm, rabItemId: $rabItemA->id);
        $this->assertTrue($service->existsApprovedFor($specificMaterial->id, $project->id, $rabItemA->id, null));
        $this->assertFalse($service->existsApprovedFor($specificMaterial->id, $project->id, $rabItemB->id, null));
        $this->assertFalse($service->existsApprovedFor($specificMaterial->id, $project->id, null, null));

        try {
            $service->assertApprovedFor($specificMaterial->id, $project->id, $rabItemB->id, null);
            $this->fail('Approval spesifik RabItem A tidak boleh menaungi RabItem B.');
        } catch (DomainException $e) {
            $this->assertSame('MATERIAL_APPROVAL_REQUIRED', $e->getMessage());
        }

        // Asimetri yang sama berlaku untuk baris MRQ: approval spesifik
        // satu baris tidak menaungi baris lain maupun panggilan tanpa baris.
        $lineMaterial = $this->materialFor($company, $branch, $unit);
        $lineA = $this->submittedMrqLine($lineMaterial, $project, $site);
        $lineB = $this->submittedMrqLine($lineMaterial, $project, $site);
        $this->approvedApproval($service, $lineMaterial, $project, $site, $pm, purchaseRequestLineId: $lineA->id);
        $this->assertTrue($service->existsApprovedFor($lineMaterial->id, $project->id, null, $lineA->id));
        $this->assertFalse($service->existsApprovedFor($lineMaterial->id, $project->id, null, $lineB->id));
        $this->assertFalse($service->existsApprovedFor($lineMaterial->id, $project->id, null, null));

        // Approval Submitted/Rejected tidak pernah memenuhi gate.
        $pendingMaterial = $this->materialFor($company, $branch, $unit);
        $pending = $service->create(['project_id' => $project->id, 'material_id' => $pendingMaterial->id], $site);
        $service->attachCertificate($pending->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $site);
        $service->submitForApproval($pending->id, $site);
        $this->assertSame('Submitted', $pending->fresh()->status);
        $this->assertFalse($service->existsApprovedFor($pendingMaterial->id, $project->id, null, null));

        $rejectedMaterial = $this->materialFor($company, $branch, $unit);
        $rejected = $service->create(['project_id' => $project->id, 'material_id' => $rejectedMaterial->id], $site);
        $service->attachCertificate($rejected->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $site);
        $rejectedRequest = $service->submitForApproval($rejected->id, $site);
        app(ApprovalService::class)->reject($rejectedRequest->id, $pm->id, 'Tidak memenuhi syarat.');
        $this->assertSame('Rejected', $rejected->fresh()->status);
        $this->assertFalse($service->existsApprovedFor($rejectedMaterial->id, $project->id, null, null));
        $this->assertFalse($service->existsApprovedFor($rejectedMaterial->id, $project->id, $rabItemA->id, $lineA->id));
    }

    public function test_attach_certificate_failure_leaves_no_orphan_objects(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        $this->useCompanyContext($site);

        $ma = app(MaterialApprovalService::class)->create([
            'project_id' => $project->id, 'material_id' => $material->id,
        ], $site);

        // Tuas kegagalan sesudah storeFile: alokasi nomor register
        // attachment melempar (pola Task 2 Tahap 3); kunci kanonis
        // wajib dibersihkan service sebelum exception diteruskan.
        $this->mock(DocumentNumberService::class, static function ($mock): void {
            $mock->shouldReceive('next')
                ->once()
                ->andThrow(new InvalidArgumentException('Company tidak ditemukan.'));
        });

        $service = app(MaterialApprovalService::class);

        try {
            $service->attachCertificate(
                $ma->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $site, 'Pabrik Contoh');
            $this->fail('Kegagalan attach sesudah store harus meneruskan exception asli.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], Storage::disk('s3')->allFiles());
            $this->assertSame(0, $ma->fresh()->certificates()->count());
        }
    }

    public function test_closed_project_rejects_create_attach_and_submit(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(MaterialApprovalService::class);

        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED,
        ]);

        try {
            $service->create(['project_id' => $closedProject->id, 'material_id' => $material->id], $site);
            $this->fail('Create pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, MaterialApproval::query()->count());

        // Submittal dibuat saat proyek masih aktif, lalu proyek ditutup.
        $ma = $service->create(['project_id' => $project->id, 'material_id' => $material->id], $site);
        $service->attachCertificate(
            $ma->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $site);
        $this->assertCount(1, Storage::disk('s3')->allFiles());

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        // Attach ditolak PROJECT_CLOSED sebelum storeFile: tidak ada
        // objek baru di disk maupun lampiran baru.
        try {
            $service->attachCertificate(
                $ma->id, UploadedFile::fake()->create('sertifikat-baru.pdf', 120, 'application/pdf'), $site);
            $this->fail('Attach pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertCount(1, Storage::disk('s3')->allFiles());
        $this->assertSame(1, $ma->fresh()->certificates()->count());

        // Submit juga ditolak sebelum approval dibuat.
        try {
            $service->submitForApproval($ma->id, $site);
            $this->fail('Submit pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame('Draft', $ma->fresh()->status);
        $this->assertSame(0, ApprovalRequest::query()
            ->where('subject_type', MaterialApproval::class)
            ->where('subject_id', $ma->id)
            ->count());
    }

    public function test_scope_strict_decision_rejects_other_branch_actor(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $foreignPm = $this->userWithRole('Project Manager', $company->id, $otherBranch->id);
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        $service = app(MaterialApprovalService::class);

        // Submittal cabang A: PM cabang B tidak dapat approve.
        $ma = $service->create(['project_id' => $project->id, 'material_id' => $material->id], $site);
        $service->attachCertificate($ma->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $site);
        $request = $service->submitForApproval($ma->id, $site);

        try {
            app(ApprovalService::class)->approve($request->id, $foreignPm->id);
            $this->fail('Approve oleh aktor cabang lain harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame('Submitted', $ma->fresh()->status);
        }

        // Submittal level-company (proyek tanpa cabang): aktor terikat
        // cabang lain juga ditolak secara strict.
        $levelProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'code' => 'PRJ002',
        ]);
        $levelMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'unit_id' => $unit->id, 'is_critical' => true,
        ]);
        $levelMaker = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $this->useCompanyContext($levelMaker);

        $levelMa = $service->create(['project_id' => $levelProject->id, 'material_id' => $levelMaterial->id], $levelMaker);
        $service->attachCertificate($levelMa->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $levelMaker);
        $levelRequest = $service->submitForApproval($levelMa->id, $levelMaker);

        try {
            app(ApprovalService::class)->approve($levelRequest->id, $foreignPm->id);
            $this->fail('Approve submittal level-company oleh aktor cabang lain harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame('Submitted', $levelMa->fresh()->status);
        }
    }

    public function test_create_validates_usable_material_rab_item_and_mrq_line(): void
    {
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
        ]);
        $otherMaterial = $this->materialFor($company, $branch, $unit);
        $inactiveMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_critical' => false, 'is_active' => false,
        ]);
        $archivedMaterial = $this->materialFor($company, $branch, $unit);
        $archivedMaterial->delete();
        $foreignRabItem = $this->rabItemForProject($otherProject, $company, $branch, $unit);
        $archivedRabItem = $this->rabItemForProject($project, $company, $branch, $unit);
        $archivedRabItem->delete();

        $mrqService = app(PurchaseRequestService::class);
        // Baris dari MRQ Draft: belum Submitted.
        $draftMrq = $mrqService->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => '10.0000']],
        ], $site);
        $draftLine = $draftMrq->lines->sole();
        // Baris dari MRQ Submitted milik proyek lain (material sama).
        $foreignLine = $this->submittedMrqLine($material, $otherProject, $site);
        // Baris MRQ Submitted se-proyek tetapi material berbeda.
        $submittedLine = $this->submittedMrqLine($material, $project, $site);

        $this->useCompanyContext($site);
        $service = app(MaterialApprovalService::class);

        $cases = [
            'material terarsip' => [
                ['project_id' => $project->id, 'material_id' => $archivedMaterial->id],
                'MATERIAL_NOT_USABLE',
            ],
            'material nonaktif' => [
                ['project_id' => $project->id, 'material_id' => $inactiveMaterial->id],
                'MATERIAL_NOT_USABLE',
            ],
            'RabItem proyek lain' => [
                ['project_id' => $project->id, 'material_id' => $material->id, 'rab_item_id' => $foreignRabItem->id],
                'RAB_ITEM_NOT_USABLE',
            ],
            'RabItem terarsip' => [
                ['project_id' => $project->id, 'material_id' => $material->id, 'rab_item_id' => $archivedRabItem->id],
                'RAB_ITEM_NOT_USABLE',
            ],
            'baris MRQ Draft' => [
                ['project_id' => $project->id, 'material_id' => $material->id, 'purchase_request_line_id' => $draftLine->id],
                'MATERIAL_APPROVAL_MATERIAL_MISMATCH',
            ],
            'baris MRQ proyek lain' => [
                ['project_id' => $project->id, 'material_id' => $material->id, 'purchase_request_line_id' => $foreignLine->id],
                'MATERIAL_APPROVAL_MATERIAL_MISMATCH',
            ],
            'baris MRQ material berbeda' => [
                ['project_id' => $project->id, 'material_id' => $otherMaterial->id, 'purchase_request_line_id' => $submittedLine->id],
                'MATERIAL_APPROVAL_MATERIAL_MISMATCH',
            ],
        ];

        foreach ($cases as $label => [$data, $expectedCode]) {
            try {
                $service->create($data, $site);
                $this->fail("Create dengan {$label} harus {$expectedCode}.");
            } catch (DomainException $e) {
                $this->assertSame($expectedCode, $e->getMessage(), $label);
            }
        }
        $this->assertSame(0, MaterialApproval::query()->count());

        // Baris MRQ Submitted se-proyek sematerial diterima; submittal
        // untuk material non-kritis juga boleh dibuat (gate is_critical
        // hanya menuntut approval pada penerbitan PO, Task 4).
        $accepted = $service->create([
            'project_id' => $project->id, 'material_id' => $material->id,
            'purchase_request_line_id' => $submittedLine->id,
        ], $site);
        $this->assertSame('Draft', $accepted->status);
        $this->assertSame((int) $submittedLine->id, (int) $accepted->purchase_request_line_id);

        $nonCriticalMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'unit_id' => $unit->id, 'is_critical' => false,
        ]);
        $nonCritical = $service->create([
            'project_id' => $project->id, 'material_id' => $nonCriticalMaterial->id,
        ], $site);
        $this->assertSame('Draft', $nonCritical->status);
    }

    public function test_filament_create_and_view_certificate_actions(): void
    {
        Storage::fake('s3');
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $material, $site] = $this->scenario();
        $site->givePermissionTo([
            'procurement.material-approvals.view',
            'procurement.material-approvals.create',
            'procurement.material-approvals.update',
            'approvals.requests.submit',
        ]);
        $this->useCompanyContext($site);
        $this->actingAs($site);
        app(ApprovalConfigService::class)->seedDefault('material_approval', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);

        $this->get('/admin/material-approvals/create')->assertOk();

        Livewire::test(CreateMaterialApproval::class)
            ->fillForm([
                'project_id' => $project->id,
                'material_id' => $material->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $ma = MaterialApproval::query()->sole();
        $this->assertSame('Draft', $ma->status);
        $this->assertSame((int) $company->id, (int) $ma->company_id);
        $this->assertSame((int) $branch->id, (int) $ma->branch_id);
        $this->assertSame((int) $project->id, (int) $ma->project_id);
        $this->assertSame((int) $material->id, (int) $ma->material_id);

        Livewire::test(ViewMaterialApproval::class, ['record' => $ma->id])
            ->assertActionVisible('attach_certificate')
            ->callAction('attach_certificate', data: [
                'file' => UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'),
                'issuer' => 'Pabrik Contoh',
            ])
            ->assertActionVisible('submit_approval')
            ->callAction('submit_approval');

        $this->assertSame('Submitted', $ma->fresh()->status);
        $cert = $ma->fresh()->certificates()->sole();
        $this->assertSame('material_certificate', $cert->type);
        $this->assertSame('Submitted', $cert->status);
        $this->assertSame('Pabrik Contoh', $cert->issuer);
        $this->assertDatabaseHas('approval_requests', [
            'subject_type' => MaterialApproval::class,
            'subject_id' => $ma->id,
            'subject_key' => 'material_approval',
            'submitted_by' => $site->id,
            'status' => ApprovalRequest::STATUS_PENDING,
        ]);
        // Satu-satunya objek kanonis di disk adalah file sertifikat;
        // temp upload Filament dibersihkan halaman view.
        $this->assertSame([$cert->file_path], Storage::disk('s3')->allFiles());
    }

    /**
     * Skenario dasar KNS/JKT/PRJ001 dengan material kritis aktif
     * se-scope dan aktor site se-company/se-cabang.
     *
     * @return array{Company, Branch, Project, Unit, Material, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $material = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
        $site = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $material, $site];
    }

    private function materialFor(Company $company, Branch $branch, Unit $unit): Material
    {
        return Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'unit_id' => $unit->id, 'is_critical' => true,
        ]);
    }

    private function rabItemForProject(Project $project, Company $company, Branch $branch, Unit $unit): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id, 'unit_id' => $unit->id,
        ]);
    }

    private function submittedMrqLine(Material $material, Project $project, User $actor): PurchaseRequestLine
    {
        $this->useCompanyContext($actor);
        $service = app(PurchaseRequestService::class);
        $mrq = $service->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => '10.0000']],
        ], $actor);
        $service->submit($mrq->id, $actor);

        return $mrq->lines->sole();
    }

    private function approvedApproval(
        MaterialApprovalService $service,
        Material $material,
        Project $project,
        User $maker,
        User $checker,
        ?int $rabItemId = null,
        ?int $purchaseRequestLineId = null,
    ): MaterialApproval {
        $data = ['project_id' => $project->id, 'material_id' => $material->id];

        if ($rabItemId !== null) {
            $data['rab_item_id'] = $rabItemId;
        }

        if ($purchaseRequestLineId !== null) {
            $data['purchase_request_line_id'] = $purchaseRequestLineId;
        }

        $ma = $service->create($data, $maker);
        $service->attachCertificate(
            $ma->id, UploadedFile::fake()->create('sertifikat.pdf', 120, 'application/pdf'), $maker);
        $request = $service->submitForApproval($ma->id, $maker);
        app(ApprovalService::class)->approve($request->id, $checker->id);

        return $ma->fresh();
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

    private function materialApprovalAuditCount(int $materialApprovalId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', MaterialApproval::class)
            ->where('auditable_id', $materialApprovalId)
            ->where('event', $event)
            ->count();
    }
}
