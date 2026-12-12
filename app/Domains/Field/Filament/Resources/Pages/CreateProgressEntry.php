<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\ProgressEntryResource;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Field\Services\ProgressEvidenceService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CreateProgressEntry extends CreateRecord
{
    protected static string $resource = ProgressEntryResource::class;

    /**
     * Urutan lampiran bukti sesudah entry tersimpan yang
     * dikunci brief: backup, before, during, after.
     *
     * @var list<string>
     */
    private const EVIDENCE_FIELDS = [
        'backup_quantity',
        'photo_before',
        'photo_during',
        'photo_after',
    ];

    /**
     * Satu-satunya pembuat pencatatan progres dari UI:
     * handleRecordCreation memanggil ProgressEntryService::create,
     * lalu ProgressEvidenceService::attachEvidence per berkas
     * bukti terisi (masing-masing opsional pada Draft). Form UI
     * tidak pernah mengirim `client_uuid` (milik sinkronisasi
     * Task 6), tidak pernah menulis model langsung, dan
     * file_path lampiran selalu kunci kanonis hasil
     * storeFile() di service — bukan path temp FileUpload.
     *
     * Penanganan state upload mengikuti pola CreateShopDrawing:
     * komponen FileUpload Filament dapat menyerahkan path string
     * temp di disk s3, sehingga isinya disalin streaming ke file
     * temp lokal dan dibungkus menjadi UploadedFile sementara
     * untuk service. Temp lokal dan temp s3 dibersihkan di
     * finally sesudah entry + seluruh attach selesai (atau
     * gagal — pola CreateShopDrawing, bukan pola ketiga);
     * cleanup kunci kanonis bila attach() di service gagal
     * adalah tanggung jawab ProgressEvidenceService, dan
     * kegagalan sesudah attach() sukses mempertahankan pasangan
     * baris + kunci kanonis yang konsisten di sana. Metadata
     * tampilan upload diisi saveQuietly sebagai bagian
     * pembuatan yang sama (tanpa audit updated kedua).
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $evidenceFiles = $this->resolveEvidenceFiles($data);

        try {
            try {
                $entry = app(ProgressEntryService::class)->create([
                    'daily_report_id' => $data['daily_report_id'] ?? null,
                    'rab_item_id' => $data['rab_item_id'] ?? null,
                    'progress_date' => ProgressEntryResource::normalizeFormDate($data['progress_date'] ?? null),
                    'period_volume' => $data['period_volume'] ?? null,
                    'measured_by' => $data['measured_by'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], $actor);
            } catch (DomainException $e) {
                throw ProgressEntryResource::mapDomainExceptionToValidation($e);
            } catch (ModelNotFoundException) {
                // Proyek laporan terarsip atau tidak ada: lookup
                // service menolak sebelum tulis apa pun; tampilkan
                // sebagai error field, bukan 404.
                throw ValidationException::withMessages([
                    'daily_report_id' => ['Laporan harian tidak ditemukan.'],
                ]);
            }

            $this->attachEvidenceFiles($entry, $evidenceFiles, $actor);

            return $entry;
        } finally {
            $this->cleanupEvidenceTemps($evidenceFiles);
        }
    }

    /**
     * Lampirkan berkas terisi ke entry tersimpan dalam urutan
     * brief memakai ProgressEvidenceService (satu-satunya pintu
     * bukti). Kegagalan domain pada fase lampiran dipetakan ke
     * error field berkas yang bersangkutan.
     *
     * @param  list<array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}>  $evidenceFiles
     */
    private function attachEvidenceFiles(ProgressEntry $entry, array $evidenceFiles, User $actor): void
    {
        foreach ($evidenceFiles as $evidenceFile) {
            try {
                $attachment = app(ProgressEvidenceService::class)->attachEvidence(
                    (int) $entry->id,
                    $evidenceFile['type'],
                    $evidenceFile['file'],
                    $actor,
                );
            } catch (DomainException $e) {
                throw ValidationException::withMessages([
                    $evidenceFile['type'] => [match ($e->getMessage()) {
                        'PROJECT_CLOSED' => 'Proyek Closed tidak dapat menerima bukti progres baru.',
                        'PROGRESS_EVIDENCE_NOT_ATTACHABLE' => 'Bukti progres hanya dapat dilampirkan pada entry Draft di laporan Draft/Submitted.',
                        default => 'Bukti progres tidak dapat dilampirkan.',
                    }],
                ]);
            } catch (ModelNotFoundException) {
                throw ValidationException::withMessages([
                    $evidenceFile['type'] => ['Bukti progres tidak dapat dilampirkan.'],
                ]);
            }

            $metadata = array_filter([
                'original_name' => $evidenceFile['originalName'],
                'mime_type' => $evidenceFile['mimeType'],
                'file_size' => $evidenceFile['fileSize'],
            ], static fn ($value): bool => $value !== null && $value !== '');

            if ($metadata !== []) {
                $attachment->forceFill($metadata);
                $attachment->saveQuietly();
            }
        }
    }

    /**
     * Normalisasi seluruh field bukti terisi menjadi
     * UploadedFile untuk service, dalam urutan brief. Kegagalan
     * di tengah jalan membersihkan temp yang sudah terlanjur
     * lahir sebelum exception diteruskan.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}>
     */
    private function resolveEvidenceFiles(array $data): array
    {
        $resolved = [];

        try {
            foreach (self::EVIDENCE_FIELDS as $type) {
                $evidenceFile = $this->resolveEvidenceFile($data, $type);

                if ($evidenceFile !== null) {
                    $resolved[] = $evidenceFile;
                }
            }
        } catch (\Throwable $e) {
            $this->cleanupEvidenceTemps($resolved);

            throw $e;
        }

        return $resolved;
    }

    /**
     * Satu field bukti: null bila kosong (opsional pada Draft);
     * UploadedFile mentah diteruskan apa adanya; path string
     * temp s3 disalin streaming ke temp lokal (pola
     * CreateShopDrawing::resolveUploadedFile).
     *
     * @param  array<string, mixed>  $data
     * @return ?array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}
     */
    private function resolveEvidenceFile(array $data, string $type): ?array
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
            $stream = $disk->readStream($rawFile);

            if ($stream === false) {
                throw ValidationException::withMessages([
                    $type => ['Berkas bukti wajib berupa file yang valid.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-progress-evidence-');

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
            $type => ['Berkas bukti wajib berupa file yang valid.'],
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
     * Bersihkan temp lokal + temp s3 seluruh berkas bukti
     * ter-resolve (pola finally CreateShopDrawing).
     *
     * @param  list<array{type: string, file: UploadedFile, localTempPath: ?string, storedTempPath: ?string, originalName: ?string, mimeType: ?string, fileSize: ?int}>  $evidenceFiles
     */
    private function cleanupEvidenceTemps(array $evidenceFiles): void
    {
        foreach ($evidenceFiles as $evidenceFile) {
            if ($evidenceFile['localTempPath'] !== null && is_file($evidenceFile['localTempPath'])) {
                unlink($evidenceFile['localTempPath']);
            }

            if ($evidenceFile['storedTempPath'] !== null) {
                Storage::disk('s3')->delete($evidenceFile['storedTempPath']);
            }
        }
    }
}
