<?php

namespace Tests\Feature\Documents;

use App\Domains\Documents\Filament\Resources\Pages\CreateDocumentAttachment;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Filament\Resources\Pages\CreateShopDrawing;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Upload guardrails Task 10 (butir g): setiap situs FileUpload yang
 * didaftar brief dipasangi acceptedFileTypes/maxSize terkunci
 * (foto JPEG/PNG 10240 KB; generik PDF/jpeg/png/xls/xlsx 20480 KB)
 * dan situs path-based memvalidasi prefix direktori temp Livewire
 * sebelum readStream/delete — path di luar prefix ditolak tanpa
 * membaca/menghapus objeknya. Situs yang menerima UploadedFile
 * object tidak disentuh selain batas komponen.
 */
class AttachmentUploadGuardTest extends TestCase
{
    use RefreshDatabase;

    private const GENERIC_TYPES = "['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']";

    private const PHOTO_TYPES = "['image/jpeg', 'image/png']";

    public function test_generic_attachment_upload_rejects_disallowed_mime_and_oversize(): void
    {
        // Form generik DocumentAttachmentResource: komponen 'file'
        // memiliki acceptedFileTypes terisi (pdf/jpeg/png/xls/xlsx)
        // dan maxSize terisi; percobaan komponen dengan berkas .txt
        // dan berkas oversize gagal validasi form.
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
                'file' => UploadedFile::fake()->create('bukti.txt', 10, 'text/plain'),
            ])
            ->call('create')
            ->assertHasFormErrors(['file']);

        $this->assertSame(0, DocumentAttachment::query()->count());

        Livewire::test(CreateDocumentAttachment::class)
            ->fillForm([
                'attachable_type' => Company::class,
                'attachable_id' => $company->id,
                'type' => 'other',
                'file' => UploadedFile::fake()->create('bukti-besar.pdf', 20481, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasFormErrors(['file']);

        $this->assertSame(0, DocumentAttachment::query()->count());
    }

    public function test_all_enumerated_upload_sites_have_locked_guardrails(): void
    {
        // Pin konfigurasi komponen pada seluruh situs yang didaftar
        // brief Task 10 (enumerasi hasil grep FileUpload::make saat
        // eksekusi, termasuk situs ProjectResource Task 7 per
        // ruling P-4): jenis + ukuran persis tabel brief.
        $generic = [
            'app/Domains/Documents/Filament/Resources/DocumentAttachmentResource.php' => 1,
            'app/Domains/Quality/Filament/Resources/QualityInspectionResource.php' => 2,
            'app/Domains/Quality/Filament/Resources/LabTestResource.php' => 1,
            'app/Domains/Documents/Filament/Resources/Pages/ViewProjectCorrespondence.php' => 1,
            'app/Domains/Procurement/Filament/Resources/Pages/ViewMaterialApproval.php' => 1,
            'app/Domains/Procurement/Filament/Resources/Pages/ViewGoodsReceipt.php' => 1,
            'app/Domains/Finance/Filament/Resources/Pages/ViewInvoice.php' => 2,
            'app/Domains/Engineering/Filament/Resources/ShopDrawingResource.php' => 1,
            'app/Domains/Engineering/Filament/Resources/TechnicalSpecificationResource.php' => 2,
            'app/Domains/Field/Filament/Resources/ProgressEntryResource.php' => 1,
            'app/Domains/Contract/Filament/Resources/ProjectResource.php' => 3,
        ];

        foreach ($generic as $file => $count) {
            $source = (string) file_get_contents(base_path($file));
            $this->assertSame(
                $count,
                substr_count($source, '->acceptedFileTypes('.self::GENERIC_TYPES.')'),
                "{$file}: acceptedFileTypes generik tidak terkunci persis {$count}x.",
            );
            $this->assertSame(
                $count,
                substr_count($source, '->maxSize(20480)'),
                "{$file}: maxSize generik 20480 tidak terkunci persis {$count}x.",
            );
        }

        $progress = (string) file_get_contents(base_path('app/Domains/Field/Filament/Resources/ProgressEntryResource.php'));
        $this->assertSame(3, substr_count($progress, '->acceptedFileTypes('.self::PHOTO_TYPES.')'));
        $this->assertSame(3, substr_count($progress, '->maxSize(10240)'));

        // Situs terdaftar tidak boleh menyisakan FileUpload telanjang.
        foreach (array_keys($generic) as $file) {
            $source = (string) file_get_contents(base_path($file));
            $this->assertSame(
                substr_count($source, 'FileUpload::make'),
                substr_count($source, '->acceptedFileTypes('),
                "{$file}: ada FileUpload::make tanpa acceptedFileTypes.",
            );
            $this->assertSame(
                substr_count($source, 'FileUpload::make'),
                substr_count($source, '->maxSize('),
                "{$file}: ada FileUpload::make tanpa maxSize.",
            );
        }
    }

    public function test_temp_path_outside_livewire_prefix_is_rejected_without_reading_or_deleting_object(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('documents/secret.pdf', 'rahasia');
        Storage::disk('s3')->put('livewire-tmp/ok.pdf', 'isi sah');

        $page = new CreateShopDrawing;
        $resolve = new ReflectionMethod($page, 'resolveUploadedFile');
        $resolve->setAccessible(true);

        try {
            $resolve->invoke($page, ['file' => 'documents/secret.pdf']);
            $this->fail('Path temp di luar prefix livewire-tmp harus ditolak ValidationException field file.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('file', $e->errors());
        }

        // Objek di luar prefix tidak dibaca menjadi upload dan tidak
        // dihapus oleh cleanup mana pun.
        Storage::disk('s3')->assertExists('documents/secret.pdf');
        $this->assertSame('rahasia', (string) Storage::disk('s3')->get('documents/secret.pdf'));

        // Path di dalam prefix tetap diterima pola existing dan
        // storedTempPath-nya adalah path itu sendiri (dibersihkan
        // pemanggil sesudah sukses).
        $resolved = $resolve->invoke($page, ['file' => 'livewire-tmp/ok.pdf']);
        $this->assertInstanceOf(UploadedFile::class, $resolved[0]);
        $this->assertSame('livewire-tmp/ok.pdf', $resolved[2]);

        if ($resolved[1] !== null && is_file((string) $resolved[1])) {
            unlink((string) $resolved[1]);
        }

        // Nama file polos temp hasil simpanan FileUpload Filament
        // di root disk (bentuk path ter-pin suite existing untuk
        // komponen tanpa ->directory()) diterima; hanya path
        // bersarang di luar prefix yang ditolak.
        Storage::disk('s3')->put('tempcopy.pdf', 'isi temp filament');
        $bare = $resolve->invoke($page, ['file' => 'tempcopy.pdf']);
        $this->assertInstanceOf(UploadedFile::class, $bare[0]);
        $this->assertSame('tempcopy.pdf', $bare[2]);

        if ($bare[1] !== null && is_file((string) $bare[1])) {
            unlink((string) $bare[1]);
        }
    }

    public function test_all_path_based_resolvers_guard_temp_prefix_before_readstream(): void
    {
        // Pin struktural (pola Task 8/9): setiap resolver path-based
        // yang didaftar brief memvalidasi prefix direktori temp
        // Livewire lewat helper assertLivewireTempPath SEBELUM
        // readStream pertamanya — path asing ditolak tanpa membaca
        // objek, dan storedTempPath yang dihapus cleanup selalu
        // lolos prefix yang sama.
        $files = [
            'app/Domains/Documents/Filament/Resources/Pages/CreateDocumentAttachment.php',
            'app/Domains/Documents/Filament/Resources/Pages/ViewProjectCorrespondence.php',
            'app/Domains/Engineering/Filament/Resources/TechnicalSpecificationResource.php',
            'app/Domains/Engineering/Filament/Resources/Pages/CreateTechnicalSpecification.php',
            'app/Domains/Engineering/Filament/Resources/Pages/CreateShopDrawing.php',
            'app/Domains/Field/Filament/Resources/Pages/Concerns/AttachesProgressEvidence.php',
            'app/Domains/Finance/Filament/Resources/Pages/ViewInvoice.php',
            'app/Domains/Procurement/Filament/Resources/Pages/ViewMaterialApproval.php',
            'app/Domains/Procurement/Filament/Resources/Pages/ViewGoodsReceipt.php',
            'app/Domains/Quality/Filament/Resources/Pages/Concerns/AttachesLabResult.php',
            'app/Domains/Quality/Filament/Resources/Pages/Concerns/AttachesQualityEvidence.php',
            'app/Domains/Contract/Filament/Resources/ProjectResource.php',
        ];

        foreach ($files as $file) {
            $source = (string) file_get_contents(base_path($file));
            $this->assertStringContainsString(
                "config('livewire.temporary_file_upload.directory', 'livewire-tmp')",
                $source,
                "{$file}: helper guard prefix temp Livewire tidak ditemukan.",
            );

            $guardPos = strpos($source, '$this->assertLivewireTempPath(');
            $guardPos = $guardPos === false ? strpos($source, 'static::assertLivewireTempPath(') : $guardPos;
            $readPos = strpos($source, 'readStream(');

            $this->assertNotFalse($guardPos, "{$file}: panggilan guard sebelum readStream tidak ditemukan.");
            $this->assertNotFalse($readPos, "{$file}: readStream tidak ditemukan.");
            $this->assertLessThan($readPos, $guardPos, "{$file}: guard prefix wajib sebelum readStream.");
        }
    }
}
