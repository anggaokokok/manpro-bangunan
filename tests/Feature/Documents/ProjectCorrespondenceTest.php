<?php

namespace Tests\Feature\Documents;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Filament\Resources\Pages\CreateProjectCorrespondence;
use App\Domains\Documents\Filament\Resources\Pages\ListProjectCorrespondences;
use App\Domains\Documents\Filament\Resources\Pages\ViewProjectCorrespondence;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Documents\Services\ProjectCorrespondenceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectCorrespondenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_outgoing_correspondence_number_is_allocated_by_service_incoming_requires_manual_number(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        $service = app(ProjectCorrespondenceService::class);

        $out = $service->create([
            'project_id' => $project->id, 'direction' => 'Outgoing', 'letter_date' => '2026-03-01',
            'subject' => 'Penyerahan shop drawing', 'recipient_name' => 'Owner',
            'number' => 'diabaikan-form',
        ], $actor);
        $this->assertSame('KNS-JKT-PRJ001-CORRESPONDENCE-2026-000001', $out->number);
        $this->assertSame('Registered', $out->status);

        // Surat masuk tanpa nomor agenda eksternal: ValidationException
        // field number, dan tidak ada record/numbering yang lahir.
        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
                'subject' => 'Undangan rapat koordinasi', 'sender_name' => 'Owner',
            ], $actor);
            $this->fail('Surat masuk tanpa nomor harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('number', $e->errors());
        }

        $in = $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Undangan rapat koordinasi', 'sender_name' => 'Owner', 'number' => 'EXT-045/III/2026',
        ], $actor);
        $this->assertSame('EXT-045/III/2026', $in->number);
        $this->assertSame(1, IssuedDocumentNumber::query()->where('document_type', 'CORRESPONDENCE')->count());
    }

    public function test_attach_letter_and_archive_lifecycle_with_closed_guard(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(ProjectCorrespondenceService::class);

        $letter = $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Instruksi perubahan', 'sender_name' => 'Owner', 'number' => 'EXT-046/III/2026',
        ], $actor);

        $attachment = $service->attachLetter($letter->id, UploadedFile::fake()->create('surat.pdf', 100, 'application/pdf'), $actor);
        $this->assertSame('correspondence_letter', $attachment->type);
        $this->assertSame(ProjectCorrespondence::class, $attachment->attachable_type);
        $this->assertSame($project->id, $attachment->project_id);
        $this->assertSame('Owner', $attachment->issuer);

        $service->archive($letter->id, $actor);
        $this->assertSame('Archived', $letter->fresh()->status);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('CORRESPONDENCE_NOT_REGISTERED');
        $service->attachLetter($letter->id, UploadedFile::fake()->create('lagi.pdf', 10, 'application/pdf'), $actor);
    }

    public function test_correspondence_validation_for_party_and_subject_and_closed_project(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(ProjectCorrespondenceService::class);

        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
                'subject' => 'Undangan rapat', 'number' => 'EXT-060/III/2026',
            ], $actor);
            $this->fail('Surat masuk tanpa pengirim harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('sender_name', $e->errors());
        }

        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Outgoing', 'letter_date' => '2026-03-02',
                'subject' => 'Penyerahan dokumen',
            ], $actor);
            $this->fail('Surat keluar tanpa penerima harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('recipient_name', $e->errors());
        }

        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
                'subject' => '   ', 'sender_name' => 'Owner', 'number' => 'EXT-061/III/2026',
            ], $actor);
            $this->fail('Perihal kosong harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('subject', $e->errors());
        }

        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Sideways', 'letter_date' => '2026-03-02',
                'subject' => 'Arah aneh', 'sender_name' => 'Owner', 'recipient_name' => 'Owner',
            ], $actor);
            $this->fail('Arah tidak dikenal harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('direction', $e->errors());
        }

        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => 'bukan-tanggal',
                'subject' => 'Tanggal aneh', 'sender_name' => 'Owner', 'number' => 'EXT-062/III/2026',
            ], $actor);
            $this->fail('Tanggal surat tidak valid harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('letter_date', $e->errors());
        }

        // Seluruh kegagalan validasi di atas tidak membakar nomor.
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'CORRESPONDENCE')->count());
        $this->assertSame(0, ProjectCorrespondence::query()->count());

        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'code' => 'PRJ002', 'status' => Project::STATUS_CLOSED,
        ]);

        try {
            $service->create([
                'project_id' => $closedProject->id, 'direction' => 'Outgoing', 'letter_date' => '2026-03-02',
                'subject' => 'Surat proyek selesai', 'recipient_name' => 'Owner',
            ], $actor);
            $this->fail('Create surat keluar pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        // PROJECT_CLOSED sebelum numbering: tidak ada baris registry baru.
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'CORRESPONDENCE')->count());
    }

    public function test_duplicate_incoming_number_for_same_project_and_direction_is_rejected_by_unique(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $otherProject = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ002']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(ProjectCorrespondenceService::class);

        $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Surat pertama', 'sender_name' => 'Owner', 'number' => 'EXT-100/III/2026',
        ], $actor);

        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-03',
                'subject' => 'Surat duplikat', 'sender_name' => 'Owner', 'number' => 'EXT-100/III/2026',
            ], $actor);
            $this->fail('Nomor masuk duplikat seproyek+searah harus ditolak unique DB.');
        } catch (QueryException) {
            $this->assertSame(1, ProjectCorrespondence::query()->where('number', 'EXT-100/III/2026')->count());
        }

        // Unique komposit mencakup proyek: nomor sama pada proyek lain sah.
        $service->create([
            'project_id' => $otherProject->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-03',
            'subject' => 'Surat proyek lain', 'sender_name' => 'Owner', 'number' => 'EXT-100/III/2026',
        ], $actor);
        $this->assertSame(1, ProjectCorrespondence::query()
            ->where('project_id', $otherProject->id)
            ->where('number', 'EXT-100/III/2026')
            ->count());
    }

    public function test_archive_twice_is_invalid_transition_with_single_audit_and_closed_project_rejects_mutations(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(ProjectCorrespondenceService::class);

        $letter = $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Instruksi perubahan', 'sender_name' => 'Owner', 'number' => 'EXT-070/III/2026',
        ], $actor);
        $service->archive($letter->id, $actor);

        try {
            $service->archive($letter->id, $actor);
            $this->fail('Arsip kedua harus CORRESPONDENCE_INVALID_TRANSITION.');
        } catch (DomainException $e) {
            $this->assertSame('CORRESPONDENCE_INVALID_TRANSITION', $e->getMessage());
        }

        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', ProjectCorrespondence::class)
            ->where('auditable_id', $letter->id)
            ->where('event', 'archived')
            ->count());

        $second = $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-04',
            'subject' => 'Surat kedua', 'sender_name' => 'Owner', 'number' => 'EXT-071/III/2026',
        ], $actor);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        try {
            $service->archive($second->id, $actor);
            $this->fail('Arsip pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame('Registered', $second->fresh()->status);

        // Attach pada proyek Closed ditolak SEBELUM file disimpan.
        try {
            $service->attachLetter($second->id, UploadedFile::fake()->create('surat.pdf', 10, 'application/pdf'), $actor);
            $this->fail('Attach pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_outsider_actor_is_rejected_strict_on_create_attach_and_archive(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $outsider = User::factory()->create(['company_id' => $foreignCompany->id]);
        $this->useCompanyContext($actor);
        $service = app(ProjectCorrespondenceService::class);

        try {
            $service->create([
                'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
                'subject' => 'Milik outsider', 'sender_name' => 'Owner', 'number' => 'EXT-080/III/2026',
            ], $outsider);
            $this->fail('Create oleh aktor luar scope harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame(0, ProjectCorrespondence::query()->count());
        }

        $letter = $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Surat sah', 'sender_name' => 'Owner', 'number' => 'EXT-081/III/2026',
        ], $actor);

        try {
            $service->attachLetter($letter->id, UploadedFile::fake()->create('surat.pdf', 10, 'application/pdf'), $outsider);
            $this->fail('Attach oleh aktor luar scope harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame([], Storage::disk('s3')->allFiles());
        }

        try {
            $service->archive($letter->id, $outsider);
            $this->fail('Arsip oleh aktor luar scope harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertSame('Registered', $letter->fresh()->status);
        }
    }

    public function test_failed_attach_letter_after_store_leaves_no_object_or_attachment(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(ProjectCorrespondenceService::class);

        $letter = $service->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Instruksi perubahan', 'sender_name' => 'Owner', 'number' => 'EXT-090/III/2026',
        ], $actor);

        // Tuas kegagalan sesudah storeFile: alokasi nomor register
        // attachment melempar (pola ruling C-04); kunci kanonis wajib
        // dibersihkan service sebelum exception diteruskan.
        $this->mock(DocumentNumberService::class, static function ($mock): void {
            $mock->shouldReceive('next')
                ->once()
                ->andThrow(new InvalidArgumentException('Company tidak ditemukan.'));
        });

        // Resolve ulang sesudah mock agar injeksi DocumentAttachmentService
        // di service korespondensi memegang instance mock tersebut.
        $service = app(ProjectCorrespondenceService::class);

        try {
            $service->attachLetter($letter->id, UploadedFile::fake()->create('surat.pdf', 100, 'application/pdf'), $actor);
            $this->fail('Kegagalan attach sesudah store harus meneruskan exception asli.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], Storage::disk('s3')->allFiles());
            $this->assertSame(0, $letter->fresh()->attachments()->count());
        }
    }

    public function test_filament_create_outgoing_persists_service_allocated_number(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['documents.correspondences.view', 'documents.correspondences.create', 'documents.correspondences.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $this->get('/admin/project-correspondences/create')->assertOk();

        Livewire::test(CreateProjectCorrespondence::class)
            ->fillForm([
                'project_id' => $project->id,
                'direction' => 'Outgoing',
                'letter_date' => '2026-03-01',
                'subject' => 'Penyerahan shop drawing',
                'recipient_name' => 'Owner',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('project_correspondences', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'direction' => 'Outgoing',
            'number' => 'KNS-JKT-PRJ001-CORRESPONDENCE-2026-000001',
            'subject' => 'Penyerahan shop drawing',
            'recipient_name' => 'Owner',
            'status' => 'Registered',
        ]);
    }

    public function test_filament_create_incoming_persists_manual_number(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['documents.correspondences.view', 'documents.correspondences.create', 'documents.correspondences.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        Livewire::test(CreateProjectCorrespondence::class)
            ->fillForm([
                'project_id' => $project->id,
                'direction' => 'Incoming',
                'letter_date' => '2026-03-02',
                'subject' => 'Undangan rapat koordinasi',
                'sender_name' => 'Owner',
                'number' => 'EXT-045/III/2026',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('project_correspondences', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'direction' => 'Incoming',
            'number' => 'EXT-045/III/2026',
            'sender_name' => 'Owner',
            'status' => 'Registered',
        ]);
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'CORRESPONDENCE')->count());
    }

    public function test_filament_view_attach_letter_and_table_archive_actions(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo(['documents.correspondences.view', 'documents.correspondences.create', 'documents.correspondences.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $letter = app(ProjectCorrespondenceService::class)->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Instruksi perubahan', 'sender_name' => 'Owner', 'number' => 'EXT-120/III/2026',
        ], $actor);

        Livewire::test(ViewProjectCorrespondence::class, ['record' => $letter->id])
            ->assertOk()
            ->assertSee('EXT-120/III/2026')
            ->assertActionVisible('attach_letter')
            ->callAction('attach_letter', data: ['file' => UploadedFile::fake()->create('surat-ui.pdf', 100, 'application/pdf')]);

        $attachment = $letter->fresh()->attachments()->sole();
        $this->assertSame('correspondence_letter', $attachment->type);
        $this->assertSame('Owner', $attachment->issuer);
        $this->assertSame('surat-ui.pdf', $attachment->original_name);
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());

        Livewire::test(ListProjectCorrespondences::class)
            ->assertTableActionVisible('archive', $letter)
            ->callTableAction('archive', $letter);

        $this->assertSame('Archived', $letter->fresh()->status);

        // Sesudah Archived aksi tempel lampiran tersembunyi (service
        // tetap menolak fail-closed CORRESPONDENCE_NOT_REGISTERED).
        Livewire::test(ViewProjectCorrespondence::class, ['record' => $letter->id])
            ->assertOk()
            ->assertActionHidden('attach_letter');
    }

    public function test_closed_project_correspondence_remains_readable_but_not_attachable(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo(['documents.correspondences.view', 'documents.correspondences.create', 'documents.correspondences.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $letter = app(ProjectCorrespondenceService::class)->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Surat sebelum proyek selesai', 'sender_name' => 'Owner', 'number' => 'EXT-130/III/2026',
        ], $actor);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        // Baca lenient termasuk proyek Closed (pola Task 5): daftar
        // dan view tetap OK; aksi tempel lampiran tersembunyi karena
        // policy update menutup proyek Closed.
        Livewire::test(ListProjectCorrespondences::class)
            ->assertOk()
            ->assertSee('EXT-130/III/2026')
            ->assertTableActionHidden('archive', $letter);

        Livewire::test(ViewProjectCorrespondence::class, ['record' => $letter->id])
            ->assertOk()
            ->assertSee('EXT-130/III/2026')
            ->assertActionHidden('attach_letter');
    }

    public function test_filament_create_duplicate_incoming_number_is_form_error_not_server_error(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $project = Project::factory()->create(['company_id' => $company->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo(['documents.correspondences.view', 'documents.correspondences.create', 'documents.correspondences.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        app(ProjectCorrespondenceService::class)->create([
            'project_id' => $project->id, 'direction' => 'Incoming', 'letter_date' => '2026-03-02',
            'subject' => 'Surat pertama', 'sender_name' => 'Owner', 'number' => 'EXT-110/III/2026',
        ], $actor);

        // Ruling C-17: jalur UI menolak duplikat sebagai error form
        // field number, bukan QueryException HTTP 500.
        Livewire::test(CreateProjectCorrespondence::class)
            ->fillForm([
                'project_id' => $project->id,
                'direction' => 'Incoming',
                'letter_date' => '2026-03-03',
                'subject' => 'Surat duplikat',
                'sender_name' => 'Owner',
                'number' => 'EXT-110/III/2026',
            ])
            ->call('create')
            ->assertHasFormErrors(['number']);

        $this->assertSame(1, ProjectCorrespondence::query()
            ->where('project_id', $project->id)
            ->where('number', 'EXT-110/III/2026')
            ->count());
    }
}
