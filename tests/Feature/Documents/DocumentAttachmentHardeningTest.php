<?php

namespace Tests\Feature\Documents;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Filament\Resources\Pages\CreateDocumentAttachment;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Filament\Resources\Pages\CreateShopDrawing;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Platform\Support\MissingCompanyContextException;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentAttachmentHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_attach_with_non_canonical_file_path_is_rejected_without_burning_number(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $otherCompany = Company::factory()->create(['code' => 'LAIN']);
        $uploader = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($uploader);
        $service = app(DocumentAttachmentService::class);

        // Path arbitrer, path tanpa segmen company/uuid, dan path kanonis
        // milik company lain sama-sama ditolak sebagai exception domain.
        foreach ([
            'documents/x.jpg',
            '../../etc/passwd',
            'documents/'.$otherCompany->id.'/2026/01/123e4567-e89b-12d3-a456-426614174000.pdf',
            'documents/'.$company->id.'/2026/01/bukan-uuid.pdf',
            '/documents/'.$company->id.'/2026/01/123e4567-e89b-12d3-a456-426614174000.pdf',
            // Path kanonis ber-newline akhir ditolak: anchor harus akhir string mutlak (\z), bukan $ yang mentoleransi "\n" akhir.
            'documents/'.$company->id.'/2026/01/123e4567-e89b-12d3-a456-426614174000.pdf'."\n",
        ] as $badPath) {
            try {
                $service->attach(Company::class, $company->id, 'other', $badPath, $uploader->id, 'PT Contoh');
                $this->fail('Path tidak kanonis harus ditolak: '.$badPath);
            } catch (DomainException $e) {
                $this->assertSame('ATTACHMENT_FILE_PATH_INVALID', $e->getMessage());
            }
        }

        // Tidak ada nomor attachment terbakar oleh penolakan di atas:
        // alokasi berikutnya tetap sequence pertama pada bucket ini.
        $key = $service->storeFile(UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'), $company->id);
        $attachment = $service->attach(Company::class, $company->id, 'other', $key, $uploader->id, 'PT Contoh');
        $this->assertStringEndsWith('-ATTACHMENT-'.now()->year.'-000001', $attachment->register_number);
    }

    public function test_attach_accepts_store_file_output_including_without_extension(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create();
        $uploader = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($uploader);
        $service = app(DocumentAttachmentService::class);

        $withExt = $service->attach(Company::class, $company->id, 'technical_specification',
            $service->storeFile(UploadedFile::fake()->create('spec.PDF', 10, 'application/pdf'), $company->id), $uploader->id);
        $this->assertSame('technical_specification', $withExt->type);

        $noExtFile = UploadedFile::fake()->create('berkas', 10, 'application/octet-stream');
        $noExt = $service->attach(Company::class, $company->id, 'correspondence_letter',
            $service->storeFile($noExtFile, $company->id), $uploader->id);
        $this->assertSame('correspondence_letter', $noExt->type);
    }

    public function test_attach_validation_order_type_then_company_context_then_path(): void
    {
        Storage::fake('s3');
        $company = Company::factory()->create();
        $uploader = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($uploader);
        $service = app(DocumentAttachmentService::class);

        // Type ngawur + path ngawur: validasi type tetap lebih dulu.
        try {
            $service->attach(Company::class, $company->id, 'type-ngawur', 'documents/x.jpg', $uploader->id);
            $this->fail('Type ngawur harus ditolak ValidationException sebelum pemeriksaan path.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // Tanpa konteks company + path ngawur: MissingCompanyContextException tetap lebih dulu.
        app(CompanyContext::class)->set(null, null, null);

        try {
            $service->attach(Company::class, $company->id, 'other', 'documents/x.jpg', $uploader->id);
            $this->fail('Tanpa konteks company harus ditolak MissingCompanyContextException sebelum pemeriksaan path.');
        } catch (MissingCompanyContextException) {
            $this->assertTrue(true);
        }
    }

    public function test_filament_create_records_client_original_name_not_temp_basename(): void
    {
        // Pola create sukses existing (test_filament_create_page_* di
        // DocumentAttachmentTest) ditambah satu assertion nama client asli:
        // upload 'gambar bukti final.PDF' harus terpersist apa adanya,
        // bukan basename path temp Filament.
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        Livewire::test(CreateDocumentAttachment::class)
            ->fillForm([
                'attachable_type' => Company::class, 'attachable_id' => $company->id,
                'type' => 'other', 'file' => UploadedFile::fake()->create('gambar bukti final.PDF', 10, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('gambar bukti final.PDF', DocumentAttachment::query()->sole()->original_name);
    }

    public function test_failed_filament_create_after_store_leaves_no_objects_on_disk(): void
    {
        // Tuas kegagalan sesudah storeFile: aktor platform (Direksi)
        // memilih company yang ada pada form — storeFile() menulis
        // kunci kanonis, attach() gagal pada alokasi nomor.
        // Sesudah kegagalan: disk kosong (kanonis dibersihkan, temp
        // dibersihkan) dan tidak ada baris.
        //
        // Deviasi tuas dari teks brief (company_id 999999 tidak ada):
        // select company_id adalah relationship select yang tervalidasi
        // exists, sehingga nilai 999999 ditolak validasi form SEBELUM
        // handleRecordCreation/storeFile — assertion disk-kosongnya
        // vakum (lolos juga sebelum perbaikan). Tuas yang benar-benar
        // mencapai attach-sesudah-store adalah mock
        // DocumentNumberService::next yang melempar (ruling C-04),
        // dengan assertion brief yang dipertahankan persis.
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create();
        $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $direksi->assignRole('Direksi');
        $this->actingAs($direksi);

        $this->mock(DocumentNumberService::class, static function ($mock): void {
            $mock->shouldReceive('next')
                ->once()
                ->andThrow(new InvalidArgumentException('Company tidak ditemukan.'));
        });

        try {
            Livewire::test(CreateDocumentAttachment::class)
                ->fillForm([
                    'company_id' => $company->id, 'attachable_type' => Company::class,
                    'attachable_id' => $company->id, 'type' => 'other',
                    'file' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
                ])
                ->call('create');
        } catch (\Throwable) {
            // Kegagalan di lapisan UI boleh tampil sebagai exception;
            // yang dikunci test ini adalah keadaan disk dan tabel sesudahnya.
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertDatabaseCount('document_attachments', 0);
    }

    public function test_failed_shop_drawing_submission_after_store_leaves_no_objects_on_disk(): void
    {
        // Paritas shop drawing (ruling C-04): tuas kegagalan sesudah
        // storeFile adalah mock DocumentNumberService::next yang
        // melempar — BUKAN penghapusan company item, yang vakum karena
        // FK cascade ikut menghapus proyek/item sehingga lookup
        // ModelNotFound berhenti sebelum storeFile. Halaman
        // CreateShopDrawing pada item berflag revisi Approved dengan
        // aktor se-company; attach() gagal pada alokasi nomor
        // sesudah kunci kanonis lahir.
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'currency_code' => 'IDR',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'unit_id' => $unit->id, 'requires_shop_drawing' => true,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $this->mock(DocumentNumberService::class, static function ($mock): void {
            $mock->shouldReceive('next')
                ->once()
                ->andThrow(new InvalidArgumentException('Company tidak ditemukan.'));
        });

        try {
            Livewire::test(CreateShopDrawing::class)
                ->fillForm([
                    'rab_item_id' => $item->id,
                    'file' => UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
                ])
                ->call('create');
        } catch (\Throwable) {
            // Kegagalan di lapisan UI boleh tampil sebagai exception;
            // yang dikunci test ini adalah keadaan disk dan tabel sesudahnya.
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, DocumentAttachment::query()->where('type', 'shop_drawing')->count());
    }

    public function test_filament_create_shop_drawing_records_client_original_name(): void
    {
        // Paritas nama client asli pada halaman CreateShopDrawing:
        // original_name terpersist dari file_names klien, bukan
        // basename path temp Filament, dan tepat satu objek kanonis
        // tertinggal di disk sesudah sukses.
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'currency_code' => 'IDR',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'unit_id' => $unit->id, 'requires_shop_drawing' => true,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)
            ->seedDefault('shop_drawing', $company->id, [
                ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ]);
        $this->actingAs($actor);

        Livewire::test(CreateShopDrawing::class)
            ->fillForm([
                'rab_item_id' => $item->id,
                'file' => UploadedFile::fake()->create('gambar workshop final.pdf', 120, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $attachment = DocumentAttachment::query()
            ->where('attachable_type', RabItem::class)
            ->where('attachable_id', $item->id)
            ->where('type', 'shop_drawing')
            ->sole();

        $this->assertSame('gambar workshop final.pdf', $attachment->original_name);
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_failed_metadata_save_after_attach_leaves_no_row_or_objects(): void
    {
        // Kegagalan SESUDAH baris lahir: attach() sukses lalu pengisian
        // metadata saveQuietly dipaksa gagal pada level DB. Tuasnya
        // trigger sqlite BEFORE UPDATE (hanya untuk test ini; suite
        // berjalan di sqlite :memory:) karena saveQuietly menekan
        // model events — listener updating tidak akan menyala dan
        // tidak membuktikan apa pun. Catch cleanup wajib menghapus
        // baris hasil attach() itu sendiri (bukan hanya kunci kanonis
        // + temp), lalu meneruskan exception asli: tidak ada
        // attachment hidup dan disk kosong sesudahnya.
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->givePermissionTo('documents.attachments.manage');
        $this->actingAs($actor);

        DB::statement(
            'CREATE TRIGGER manpro_force_metadata_fail BEFORE UPDATE ON document_attachments '
            ."BEGIN SELECT RAISE(ABORT, 'Metadata save dipaksa gagal.'); END"
        );

        $caught = null;

        try {
            Livewire::test(CreateDocumentAttachment::class)
                ->fillForm([
                    'attachable_type' => Company::class, 'attachable_id' => $company->id,
                    'type' => 'other', 'file' => UploadedFile::fake()->create('bukti final.pdf', 10, 'application/pdf'),
                ])
                ->call('create');
        } catch (\Throwable $e) {
            $caught = $e;
        }

        // Exception asli dari kegagalan metadata terus dilempar (bukan
        // tertelan lapisan UI), dan kompensasi catch membersihkan
        // baris + kunci kanonis + temp.
        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertStringContainsString('Metadata save dipaksa gagal.', $caught->getMessage());
        $this->assertDatabaseCount('document_attachments', 0);
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }
}
