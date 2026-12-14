<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\TechnicalSpecificationResource;
use App\Domains\Engineering\Services\TechnicalSpecificationService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CreateTechnicalSpecification extends CreateRecord
{
    protected static string $resource = TechnicalSpecificationResource::class;

    /**
     * Satu-satunya pembuat spesifikasi dari UI: handleRecordCreation
     * memanggil TechnicalSpecificationService::attachSpecification
     * (storeFile kanonis -> attach Draft revisi berikutnya); service
     * tidak submit lampiran maupun mengajukan approval — pengajuan
     * mengikuti jalur attachment existing. Nilai form tidak pernah
     * diisi langsung ke model.
     *
     * Penanganan state upload mengikuti pola Task 2
     * (CreateShopDrawing): komponen FileUpload Filament dapat
     * menyerahkan path string temp di disk s3, sehingga isinya
     * disalin streaming ke file temp lokal, dibungkus menjadi
     * UploadedFile sementara, dan diteruskan ke service yang
     * menulisnya lewat storeFile() sebagai satu-satunya pembuat
     * kunci kanonis. File temp lokal dan temp s3 dibersihkan di
     * finally — sesudah service selesai, bukan sebelum attach
     * sukses — juga bila service menolak; cleanup kunci kanonis
     * bila attach() gagal adalah tanggung jawab
     * TechnicalSpecificationService::attachSpecification().
     *
     * Nama asli klien dibaca dari $data['file_names'] (diisi Filament
     * lewat ->storeFileNamesIn('file_names') pada field file) dan
     * itulah yang terpersist sebagai original_name; basename path
     * temp hanya fallback jalur UploadedFile mentah/legacy.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        [$uploadedFile, $localTempPath, $storedTempPath] = $this->resolveUploadedFile($data);

        $originalName = $this->clientOriginalName($data, $uploadedFile->getClientOriginalName());
        $mimeType = $uploadedFile->getMimeType() ?: null;
        $fileSize = $uploadedFile->getSize() !== false ? (int) $uploadedFile->getSize() : null;
        $issuer = isset($data['issuer']) && trim((string) $data['issuer']) !== ''
            ? trim((string) $data['issuer'])
            : null;

        try {
            $attachment = app(TechnicalSpecificationService::class)->attachSpecification(
                (int) $data['rab_item_id'],
                $uploadedFile,
                $actor,
                $issuer,
            );

            // Metadata tampilan dari upload adalah bagian dari
            // pembuatan yang sama: diisi saveQuietly agar tidak
            // menjadi baris audit updated kedua (prinsip satu baris
            // per perubahan bisnis, pola CreateDocumentAttachment).
            $metadata = array_filter([
                'original_name' => $originalName,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
            ], static fn ($value): bool => $value !== null && $value !== '');

            if ($metadata !== []) {
                $attachment->forceFill($metadata);
                $attachment->saveQuietly();
            }

            return $attachment;
        } catch (DomainException $e) {
            throw TechnicalSpecificationResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Item/proyek terarsip atau tidak ada: lookup anti-arsip
            // service menolak sebelum file disimpan; tampilkan
            // sebagai error field, bukan 404.
            throw ValidationException::withMessages([
                'rab_item_id' => ['Item RAB tidak tersedia untuk penempelan spesifikasi baru.'],
            ]);
        } finally {
            if ($localTempPath !== null && is_file($localTempPath)) {
                unlink($localTempPath);
            }

            if ($storedTempPath !== null) {
                Storage::disk('s3')->delete($storedTempPath);
            }
        }
    }

    /**
     * Normalisasi state FileUpload menjadi UploadedFile untuk
     * service. Mengembalikan [file, path temp lokal|null, path temp
     * s3|null]; pemanggil wajib membersihkan keduanya di finally.
     *
     * @param  array<string, mixed>  $data
     * @return array{UploadedFile, ?string, ?string}
     */
    private function resolveUploadedFile(array $data): array
    {
        $rawFile = $data['file'] ?? null;

        if (is_array($rawFile)) {
            $rawFile = array_values($rawFile)[0] ?? null;
        }

        if ($rawFile instanceof UploadedFile) {
            return [$rawFile, null, null];
        }

        if (is_string($rawFile) && $rawFile !== '') {
            $disk = Storage::disk('s3');
            $this->assertLivewireTempPath($rawFile, 'file');
            $stream = $disk->readStream($rawFile);

            if ($stream === false) {
                throw ValidationException::withMessages([
                    'file' => ['File spesifikasi wajib diunggah.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-technical-specification-');

            if ($tempPath === false) {
                fclose($stream);

                throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
            }

            try {
                $target = fopen($tempPath, 'wb');

                if ($target === false) {
                    throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
                }

                try {
                    if (stream_copy_to_stream($stream, $target) === false) {
                        throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
                    }
                } finally {
                    fclose($target);
                }
            } catch (\Throwable $e) {
                fclose($stream);
                unlink($tempPath);

                throw $e;
            }

            fclose($stream);

            return [
                new UploadedFile($tempPath, basename($rawFile), null, 0, true),
                $tempPath,
                $rawFile,
            ];
        }

        throw ValidationException::withMessages([
            'file' => ['File spesifikasi wajib diunggah.'],
        ]);
    }

    /**
     * Nama file client asli dari $data['file_names'] (diisi Filament
     * lewat ->storeFileNamesIn('file_names'); field single-file
     * terdehidrasi sebagai string). Fallback bila kosong: nama jalur
     * UploadedFile mentah, terakhir basename path temp (hanya jalur
     * non-Filament/legacy).
     *
     * @param  array<string, mixed>  $data
     */
    private function clientOriginalName(array $data, ?string $fallback): ?string
    {
        $stored = $data['file_names'] ?? null;

        if (is_array($stored)) {
            $stored = array_values($stored)[0] ?? null;
        }

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return $fallback;
    }

    /**
     * Guard prefix temp Livewire (Task 10): path dari state
     * FileUpload hanya boleh menunjuk objek temp (di bawah
     * prefix temp Livewire atau nama polos temp Filament di
     * root disk); path bersarang di luar prefix ditolak tanpa
     * dibaca lewat readStream maupun dihapus lewat delete.
     *
     * @throws ValidationException
     */
    private function assertLivewireTempPath(string $path, string $field): void
    {
        $prefix = rtrim((string) (config('livewire.temporary_file_upload.directory', 'livewire-tmp') ?: 'livewire-tmp'), '/').'/';
        // Bentuk sah path temp: di bawah prefix temp Livewire,
        // atau nama file polos hasil simpanan FileUpload Filament
        // di root disk (tanpa direktori — dibuktikan suite
        // existing). Path bersarang lain (mis. kunci kanonis
        // documents/...) selalu ditolak.
        $isBareTempName = $path !== '' && ! str_contains($path, '/') && ! str_contains($path, '\\');

        if (! str_starts_with($path, $prefix) && ! $isBareTempName) {
            throw ValidationException::withMessages([
                $field => ['File upload harus berupa file temp yang valid.'],
            ]);
        }
    }
}
