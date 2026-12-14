<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use App\Domains\Procurement\Filament\Resources\MaterialApprovalResource;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Services\MaterialApprovalService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Halaman view submittal material: infolist header + sertifikat
 * (dari MaterialApprovalResource::infolist) dengan aksi header
 * `attach_certificate` (FileUpload + issuer) dan `submit_approval`,
 * keduanya memanggil MaterialApprovalService. Tidak ada aksi
 * approve/reject di halaman ini: keputusan hanya lewat inbox
 * ApprovalService.
 */
class ViewMaterialApproval extends ViewRecord
{
    protected static string $resource = MaterialApprovalResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('attach_certificate')
                ->label('Lampirkan sertifikat')
                ->form([
                    FileUpload::make('file')
                        ->label('File sertifikat')
                        ->disk('s3')
                        ->storeFileNamesIn('file_names')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(20480)
                        ->required(),
                    TextInput::make('issuer')
                        ->label('Penerbit sertifikat')
                        ->nullable()
                        ->maxLength(255),
                ])
                ->visible(fn (): bool => $this->canAttachCertificate())
                ->action(function (array $data): void {
                    $this->runAttachCertificate($data);
                }),
            Action::make('submit_approval')
                ->label('Ajukan persetujuan')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canSubmitApproval())
                ->action(function (): void {
                    $this->runSubmitApproval();
                }),
        ];
    }

    /**
     * Sertifikat baru hanya pada submittal Draft/Rejected oleh aktor
     * yang boleh update record (policy menutup proyek Closed dan
     * menuntut scope strict).
     */
    private function canAttachCertificate(): bool
    {
        $user = auth()->user();

        return $this->record instanceof MaterialApproval
            && in_array($this->record->status, [MaterialApproval::STATUS_DRAFT, MaterialApproval::STATUS_REJECTED], true)
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    /**
     * Pengajuan approval hanya pada submittal Draft/Rejected oleh
     * aktor yang lolos policy submit submittal (approvals.requests.
     * submit + strict + bukan Closed) DAN gerbang pengajuan umum
     * ApprovalRequestPolicy::submit untuk subject_key ini; service
     * memeriksa ulang semuanya.
     */
    private function canSubmitApproval(): bool
    {
        $user = auth()->user();

        return $this->record instanceof MaterialApproval
            && in_array($this->record->status, [MaterialApproval::STATUS_DRAFT, MaterialApproval::STATUS_REJECTED], true)
            && $user instanceof User
            && $user->can('submit', $this->record)
            && app(ApprovalRequestPolicy::class)->submit($user, 'material_approval');
    }

    /**
     * Aksi attach_certificate: file dari form aksi dilewatkan ke
     * MaterialApprovalService::attachCertificate lewat normalisasi
     * upload pola Task 2 Tahap 3 (streaming temp, temp dibersihkan
     * sesudah service selesai — bukan sebelum attach sukses; cleanup
     * kunci kanonis bila attach() gagal adalah tanggung jawab
     * service). Metadata tampilan diisi saveQuietly dalam cakupan
     * try yang sama (pola Create generik / ViewProjectCorrespondence).
     *
     * @param  array<string, mixed>  $data
     */
    private function runAttachCertificate(array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof MaterialApproval
            || ! $actor->can('update', $this->record)) {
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
            $certificate = app(MaterialApprovalService::class)->attachCertificate(
                (int) $this->record->getKey(),
                $uploadedFile,
                $actor,
                $issuer,
            );

            $metadata = array_filter([
                'original_name' => $originalName,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
            ], static fn ($value): bool => $value !== null && $value !== '');

            if ($metadata !== []) {
                $certificate->forceFill($metadata);
                $certificate->saveQuietly();
            }

            Notification::make()
                ->title('Sertifikat material berhasil dilampirkan.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data submittal material tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(MaterialApprovalResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Submittal material tidak ditemukan.')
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
     * Aksi submit_approval: delegasikan ke
     * MaterialApprovalService::submitForApproval; gerbang UI policy
     * diperiksa ulang di handler sebelum service dipanggil.
     */
    private function runSubmitApproval(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof MaterialApproval
            || ! $actor->can('submit', $this->record)
            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'material_approval')) {
            abort(403);
        }

        try {
            app(MaterialApprovalService::class)->submitForApproval(
                (int) $this->record->getKey(),
                $actor,
            );

            Notification::make()
                ->title('Submittal material berhasil diajukan untuk persetujuan.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data submittal material tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(MaterialApprovalResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Submittal material tidak ditemukan.')
                ->danger()
                ->send();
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
                    'file' => ['File sertifikat wajib diunggah.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-material-certificate-');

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
            'file' => ['File sertifikat wajib diunggah.'],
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
