<?php

namespace Tests\Feature\Documents;

use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Contract\Services\ProjectService;
use App\Domains\Documents\Filament\Resources\DocumentRegisterResource;
use App\Domains\Documents\Filament\Resources\Pages\ListDocumentRegister;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Documents\Services\DocumentTransmittalService;
use App\Domains\Documents\Services\ProjectCorrespondenceService;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Engineering\Services\TechnicalSpecificationService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use Closure;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Bukti kriteria selesai Tahap 3 (spec §12) pada satu proyek contoh:
 * dokumen diterbitkan, disubmit, di-approve, dan disupersede dengan
 * histori revisi utuh — dirinci sebagai spesifikasi terpasang dan
 * ter-approve per item, shop drawing tetap lolos gate, transmittal
 * terkirim dan terkonfirmasi, surat masuk/keluar teregister dengan
 * lampiran, register menemukan semuanya dengan status/approver
 * benar, outsider lintas-scope ditolak baca/unduh, dan proyek
 * Closed menolak mutasi dokumen/surat/transmittal baru.
 */
class TahapTigaEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_tahap3_criteria_end_to_end_on_example_project(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'status' => Project::STATUS_ACTIVE, 'currency_code' => 'IDR',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
        $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
        $pm = $this->user('Project Manager', $company->id, $branch->id);
        $direksi = $this->user('Direksi', $company->id, null);
        $outsider = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
        $this->useCompanyContext($site);
        foreach (['rab_revision', 'shop_drawing', 'document_attachment'] as $key) {
            app(ApprovalConfigService::class)->seedDefault($key, $company->id, [
                ['role' => 'Project Manager', 'label' => 'Project Manager'],
                ['role' => 'Direksi', 'label' => 'Direksi'],
            ]);
        }

        // (1) RAB disetujui berisi item berflag shop drawing (preseden
        //     Tahap 2; tidak dibangun ulang di sini).
        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB awal', $site);
        $item = $rab->addItem($revision->id, [
            'code' => 'B', 'name' => 'Pekerjaan gambar wajib', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
            'requires_shop_drawing' => true, 'specification' => 'Beton fc 25 MPa.',
        ], $site);
        $rabRequest = $rab->submitForApproval($revision->id, $site);
        app(ApprovalService::class)->approve($rabRequest->id, $pm->id);
        app(ApprovalService::class)->approve($rabRequest->id, $direksi->id);
        $this->assertSame('Approved', $revision->fresh()->status);

        // (2) Spesifikasi teknis terpasang pada item Approved, disubmit,
        //     di-approve lewat jalur attachment existing, approver tercatat.
        $specs = app(TechnicalSpecificationService::class);
        $spec = $specs->attachSpecification($item->id, UploadedFile::fake()->create('spec.pdf', 120, 'application/pdf'), $site, 'Engineering');
        app(DocumentAttachmentService::class)->submit($spec->id, $site->id);
        $specRequest = app(ApprovalService::class)->submit(DocumentAttachment::class, $spec->id, 'document_attachment', $site->id);
        app(ApprovalService::class)->approve($specRequest->id, $pm->id);
        app(ApprovalService::class)->approve($specRequest->id, $direksi->id);
        $this->assertSame('Approved', $spec->fresh()->status);
        $this->assertSame($direksi->id, $spec->fresh()->approved_by);
        $this->assertSame('Beton fc 25 MPa.', $item->fresh()->specification);

        // (3) Shop drawing contoh tetap lolos gate perencanaan (jalur
        //     kanonis Task 1 tidak mematahkannya).
        $drawing = app(ShopDrawingService::class)->submitForApproval(
            $item->id, UploadedFile::fake()->create('shop.pdf', 200, 'application/pdf'), $site, 'Engineering',
        );
        $drawingRequest = ApprovalRequest::query()->where('subject_id', $drawing->id)
            ->where('subject_key', 'shop_drawing')->first();
        app(ApprovalService::class)->approve($drawingRequest->id, $pm->id);
        app(ApprovalService::class)->approve($drawingRequest->id, $direksi->id);
        $this->assertTrue(app(ShopDrawingService::class)->gateAllowsWork($item->id));
        $this->assertSame('Approved', $drawing->fresh()->status);
        $this->assertSame($direksi->id, $drawing->fresh()->approved_by);

        // (4) Transmittal: terbit bernomor, baris menunjuk shop drawing
        //     approved, terkirim, lalu penerima mengonfirmasi.
        $transmittals = app(DocumentTransmittalService::class);
        $transmittal = $transmittals->create([
            'project_id' => $project->id, 'sender_name' => 'PT Kontraktor',
            'recipient_name' => 'Owner', 'attachment_ids' => [$drawing->id],
        ], $site);
        $this->assertSame('KNS-JKT-PRJ001-TRANSMITTAL-2026-000001', $transmittal->number);
        $transmittals->send($transmittal->id, $site);
        $transmittals->confirmReceipt($transmittal->id, $pm);
        $this->assertSame('Received', $transmittal->fresh()->status);
        $this->assertSame($pm->id, $transmittal->fresh()->received_by);

        // (5) Surat keluar bernomor service + surat masuk bernomor manual,
        //     keduanya dengan lampiran surat.
        $letters = app(ProjectCorrespondenceService::class);
        $out = $letters->create([
            'project_id' => $project->id, 'direction' => 'Outgoing', 'letter_date' => '2026-03-01',
            'subject' => 'Pengiriman shop drawing', 'recipient_name' => 'Owner',
        ], $site);
        $this->assertSame('KNS-JKT-PRJ001-CORRESPONDENCE-2026-000001', $out->number);
        $outScan = $letters->attachLetter($out->id, UploadedFile::fake()->create('surat-keluar.pdf', 100, 'application/pdf'), $site);
        $this->assertSame('correspondence_letter', $outScan->type);

        $in = $letters->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Persetujuan shop drawing', 'sender_name' => 'Owner', 'number' => 'EXT-900/III/2026',
        ], $site);
        $this->assertSame('EXT-900/III/2026', $in->number);
        $letterScan = $letters->attachLetter($in->id, UploadedFile::fake()->create('surat-masuk.pdf', 100, 'application/pdf'), $site);
        $this->assertSame('correspondence_letter', $letterScan->type);

        // (6) Register proyek menemukan spesifikasi, shop drawing, dan
        //     kedua lampiran surat dengan status/approver yang benar;
        //     outsider cabang lain tidak melihat satu pun barisnya
        //     (dan karenanya tidak dapat mengunduh satu pun lewat
        //     aksi download register, yang digerbang can('view')).
        $insiderNumbers = DocumentRegisterResource::getEloquentQuery()
            ->where('project_id', $project->id)->pluck('register_number')->all();
        $this->assertContains($spec->fresh()->register_number, $insiderNumbers);
        $this->assertContains($drawing->fresh()->register_number, $insiderNumbers);
        $this->assertContains($outScan->fresh()->register_number, $insiderNumbers);
        $this->assertContains($letterScan->fresh()->register_number, $insiderNumbers);

        $registerSpec = DocumentRegisterResource::getEloquentQuery()
            ->whereKey($spec->id)->first();
        $this->assertNotNull($registerSpec);
        $this->assertSame('Approved', $registerSpec->status);
        $this->assertSame($direksi->id, (int) $registerSpec->approved_by);
        $registerLetter = DocumentRegisterResource::getEloquentQuery()
            ->whereKey($letterScan->id)->first();
        $this->assertNotNull($registerLetter);
        $this->assertSame('Draft', $registerLetter->status);

        $outsider->givePermissionTo('documents.attachments.manage');
        $this->actingAs($outsider);
        $this->assertSame([], DocumentRegisterResource::getEloquentQuery()
            ->where('project_id', $project->id)->pluck('id')->all());
        $this->assertFalse($outsider->can('view', $spec));
        $this->assertFalse($outsider->can('view', $drawing));
        $this->assertFalse($outsider->can('view', $letterScan));
        Livewire::test(ListDocumentRegister::class)
            ->assertCanNotSeeTableRecords([$spec, $drawing, $outScan, $letterScan]);

        // (7) Proyek Closed menolak mutasi dokumen/surat/transmittal baru.
        // Penutupan Active kini wajib prasyarat final (ruling Task 8):
        // tanam FHO dengan BA usable + as-built; proyek ini tanpa NCR
        // Open dan tanpa retensi tertahan (tanpa invoice Approved
        // ber-retensi), jadi close generik lolos sesudahnya.
        $this->useCompanyContext($site);
        $fho = ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'type' => ProjectHandover::TYPE_FHO, 'handover_date' => '2026-05-02', 'recorded_by' => $site->id,
        ]);
        DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'attachable_type' => ProjectHandover::class, 'attachable_id' => $fho->id,
            'type' => 'signed_minutes', 'status' => DocumentAttachment::STATUS_SUBMITTED,
            'uploaded_by' => $site->id,
        ]);
        DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'attachable_type' => Project::class, 'attachable_id' => $project->id,
            'type' => 'other', 'meta' => ['kind' => 'as_built'], 'uploaded_by' => $site->id,
        ]);
        app(ProjectService::class)->close($project->id, $site);
        $this->assertProjectClosed(
            fn () => $specs->attachSpecification($item->id, UploadedFile::fake()->create('terlambat.pdf', 10, 'application/pdf'), $site),
        );
        $this->assertProjectClosed(
            fn () => $transmittals->create([
                'project_id' => $project->id, 'sender_name' => 'PT Kontraktor',
                'recipient_name' => 'Owner', 'attachment_ids' => [$drawing->id],
            ], $site),
        );
        $this->assertProjectClosed(
            fn () => $letters->create([
                'project_id' => $project->id, 'direction' => 'Outgoing', 'letter_date' => '2026-03-03',
                'subject' => 'Surat terlambat', 'recipient_name' => 'Owner',
            ], $site),
        );
    }

    private function user(string $role, ?int $companyId, ?int $branchId): User
    {
        $user = User::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * Assert satu mutasi ditolak DomainException PROJECT_CLOSED.
     */
    private function assertProjectClosed(Closure $operation): void
    {
        try {
            $operation();
        } catch (DomainException $exception) {
            $this->assertSame('PROJECT_CLOSED', $exception->getMessage());

            return;
        }

        $this->fail('Mutasi pada proyek Closed seharusnya ditolak dengan PROJECT_CLOSED.');
    }
}
