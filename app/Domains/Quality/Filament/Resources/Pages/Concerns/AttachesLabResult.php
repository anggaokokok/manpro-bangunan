<?php

namespace App\Domains\Quality\Filament\Resources\Pages\Concerns;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Services\LabTestService;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Logika halaman berkas hasil lab bersama untuk halaman create dan
 * edit LabTest (pola AttachesQualityEvidence Task 1): resolusi
 * state FileUpload `lab_result` menjadi UploadedFile, pelampiran
 * lewat LabTestService::attachResult (tipe tunggal `lab_result`),
 * dan cleanup temp.
 *
 * Pemanggilan create/update uji tetap spesifik per page di luar
 * trait ini; page wajib membungkus resolve -> uji -> attach dalam
 * try/finally dengan cleanupResultTemps() di finally agar temp
 * lokal dan temp s3 tidak tertinggal, dan trait ini tidak pernah
 * menghapus kunci kanonis — cleanup kunci kanonis bila attach()
 * di service gagal adalah tanggung jawab LabTestService,
 * file_path selalu kunci hasil storeFile() di sana.
 */
trait AttachesLabResult
{
    /**
     * Satu field berkas hasil lab yang dikunci brief: `lab_result`
     * (opsional pada Draft). Sertifikat material
     * `material_certificate` Tahap 4 tidak termasuk.
     *
     * @var string
     */
    private const RESULT_FIELD = 'lab_result';

    /**
     * Lampirkan berkas terisi ke uji tersimpan memakai
     * LabTestService (satu-satunya pintu bukti hasil lab).
     * Kegagalan domain pada fase lampiran dipetakan ke error field
     * berkas yang bersangkutan.
     *
     * @param  array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}|null  $resultFile
     */
    private function attachResultFile(LabTest $labTest, ?array $resultFile, User $actor): void
    {
        if ($resultFile === null) {
            return;
        }

        try {
            $attachment = app(LabTestService::class)->attachResult(
                (int) $labTest->id,
                $resultFile['file'],
                $actor,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages([
                self::RESULT_FIELD => [match ($e->getMessage()) {
                    'PROJECT_CLOSED' => 'Proyek Closed tidak dapat menerima hasil lab baru.',
                    'LAB_TEST_NOT_ATTACHABLE' => 'Hasil lab hanya dapat dilampirkan pada uji Draft.',
                    default => 'Hasil lab tidak dapat dilampirkan.',
                }],
            ]);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                self::RESULT_FIELD => ['Hasil lab tidak dapat dilampirkan.'],
            ]);
        }

        $metadata = array_filter([
            'original_name' => $resultFile['originalName'],
            'mime_type' => $resultFile['mimeType'],
            'file_size' => $resultFile['fileSize'],
        ], static fn ($value): bool => $value !== null && $value !== '');

        if ($metadata !== []) {
            $attachment->forceFill($metadata);
            $attachment->saveQuietly();
        }
    }

    /**
     * Normalisasi field hasil lab terisi menjadi UploadedFile untuk
     * service. Kegagalan di tengah jalan membersihkan temp yang
     * sudah terlanjur lahir sebelum exception diteruskan.
     *
     * @param  array<string, mixed>  $data
     * @return array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}|null
     */
    private function resolveResultFile(array $data): ?array
    {
        // resolveSingleResultFile membersihkan temp lokal/s3-nya
        // sendiri bila gagal di tengah jalan (satu field saja).
        return $this->resolveSingleResultFile($data, self::RESULT_FIELD);
    }

    /**
     * Satu field hasil lab: null bila kosong (opsional pada Draft);
     * UploadedFile mentah diteruskan apa adanya; path string temp
     * s3 disalin streaming ke temp lokal (pola
     * AttachesQualityEvidence).
     *
     * @param  array<string, mixed>  $data
     * @return array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}|null
     */
    private function resolveSingleResultFile(array $data, string $type): ?array
    {
        $rawFile = $data[$type] ?? null;

        if (is_array($rawFile)) {
            $rawFile = array_values($rawFile)[0] ?? null;
        }

        if ($rawFile === null || $rawFile === '') {
            return null;
        }

        if ($rawFile instanceof UploadedFile) {
            return [
                'type' => $type,
                'file' => $rawFile,
                'localTempPath' => null,
                'storedTempPath' => null,
                'originalName' => $this->clientOriginalName($data, $type, $rawFile->getClientOriginalName()),
                'mimeType' => $rawFile->getMimeType() ?: null,
                'fileSize' => $rawFile->getSize() !== false ? (int) $rawFile->getSize() : null,
            ];
        }

        if (is_string($rawFile)) {
            $disk = Storage::disk('s3');
            $this->assertLivewireTempPath($rawFile, $type);
            $stream = $disk->readStream($rawFile);

            if ($stream === false) {
                throw ValidationException::withMessages([
                    $type => ['Berkas hasil lab wajib berupa file yang valid.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-lab-result-');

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
            $uploadedFile = new UploadedFile($tempPath, basename($rawFile), null, 0, true);

            return [
                'type' => $type,
                'file' => $uploadedFile,
                'localTempPath' => $tempPath,
                'storedTempPath' => $rawFile,
                'originalName' => $this->clientOriginalName($data, $type, basename($rawFile)),
                'mimeType' => $uploadedFile->getMimeType() ?: null,
                'fileSize' => $uploadedFile->getSize() !== false ? (int) $uploadedFile->getSize() : null,
            ];
        }

        throw ValidationException::withMessages([
            $type => ['Berkas hasil lab wajib berupa file yang valid.'],
        ]);
    }

    /**
     * Nama file client asli dari $data[<field>_names] (diisi
     * Filament lewat ->storeFileNamesIn); fallback parameter.
     *
     * @param  array<string, mixed>  $data
     */
    private function clientOriginalName(array $data, string $type, ?string $fallback): ?string
    {
        $stored = $data[$type.'_names'] ?? null;

        if (is_array($stored)) {
            $stored = array_values($stored)[0] ?? null;
        }

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return $fallback;
    }

    /**
     * Bersihkan temp lokal + temp s3 hasil resolve. Kunci kanonis
     * hasil storeFile() tidak disentuh di sini.
     *
     * @param  array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}|null  $resultFile
     */
    private function cleanupResultTemps(?array $resultFile): void
    {
        if ($resultFile === null) {
            return;
        }

        if ($resultFile['localTempPath'] !== null && is_file($resultFile['localTempPath'])) {
            unlink($resultFile['localTempPath']);
        }

        if ($resultFile['storedTempPath'] !== null) {
            Storage::disk('s3')->delete($resultFile['storedTempPath']);
        }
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
