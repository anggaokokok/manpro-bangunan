<?php

namespace Tests\Feature\Documents;

use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Platform\Support\MissingCompanyContextException;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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
}
