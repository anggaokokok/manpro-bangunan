<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\ProjectCorrespondenceResource;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Documents\Services\ProjectCorrespondenceService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Halaman view surat: infolist header + lampiran surat (dari
 * ProjectCorrespondenceResource::infolist) dengan aksi
 * `attach_letter` khusus status Registered yang memanggil
 * ProjectCorrespondenceService::attachLetter. Tidak ada edit
 * generik di halaman ini; pengarsipan berada di tabel daftar.
 */
class ViewProjectCorrespondence extends ViewRecord
{
    protected static string $resource = ProjectCorrespondenceResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('attach_letter')
                ->label('Tambah lampiran surat')
                ->form([
                    FileUpload::make('file')
                        ->label('File surat')
                        ->disk('s3')
                        ->storeFileNamesIn('file_names')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(20480)
                        ->required(),
                ])
                ->visible(fn (): bool => $this->canAttachLetter())
                ->action(function (array $data): void {
                    $this->runAttachLetter($data);
                }),
        ];
    }

    /**
     * Lampiran baru hanya pada surat Registered oleh aktor yang
     * boleh update record (policy menutup proyek Closed dan
     * menuntut scope strict).
     */
    private function canAttachLetter(): bool
    {
        $user = auth()->user();

        return $this->record instanceof ProjectCorrespondence
            && $this->record->status === ProjectCorrespondence::STATUS_REGISTERED
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    /**
     * Aksi attach_letter: file dari form aksi dilewatkan ke
     * ProjectCorrespondenceService::attachLetter lewat
     * normalisasi upload pola Task 2 (streaming temp, temp
     * dibersihkan sesudah service selesai — bukan sebelum attach
     * sukses; cleanup kunci kanonis bila attach() gagal adalah
     * tanggung jawab service). Metadata tampilan diisi saveQuietly
     * dalam cakupan try yang sama (pola Task 2).
     *
     * @param  array<string, mixed>  $data
     */
    private function runAttachLetter(array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof ProjectCorrespondence
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        [$uploadedFile, $localTempPath, $storedTempPath] = $this->resolveUploadedFile($data);

        $originalName = $this->clientOriginalName($data, $uploadedFile->getClientOriginalName());
        $mimeType = $uploadedFile->getMimeType() ?: null;
        $fileSize = $uploadedFile->getSize() !== false ? (int) $uploadedFile->getSize() : null;

        try {
            $attachment = app(ProjectCorrespondenceService::class)->attachLetter(
                (int) $this->record->getKey(),
                $uploadedFile,
                $actor,
            );

            $metadata = array_filter([
                'original_name' => $originalName,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
            ], static fn ($value): bool => $value !== null && $value !== '');

            if ($metadata !== []) {
                $attachment->forceFill($metadata);
                $attachment->saveQuietly();
            }

            Notification::make()
                ->title('Lampiran surat berhasil ditambahkan.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data korespondensi tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(ProjectCorrespondenceResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Surat tidak ditemukan.')
                ->danger()
                ->send();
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
     * Normalisasi state FileUpload aksi menjadi UploadedFile.
     * Mengembalikan [file, path temp lokal|null, path temp s3|null];
     * pemanggil wajib membersihkan keduanya di finally.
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
                    'file' => ['File surat wajib diunggah.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-correspondence-');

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
            'file' => ['File surat wajib diunggah.'],
        ]);
    }

    /**
     * Nama file client asli dari $data['file_names'] (diisi Filament
     * lewat ->storeFileNamesIn('file_names')). Fallback bila kosong:
     * nama jalur UploadedFile mentah.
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
