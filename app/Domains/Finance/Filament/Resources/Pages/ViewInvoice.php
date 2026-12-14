<?php

namespace App\Domains\Finance\Filament\Resources\Pages;

use App\Domains\Finance\Filament\Resources\InvoiceResource;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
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
 * Halaman view termin: infolist header + baris + berkas gate
 * (dari InvoiceResource::infolist) dengan aksi header lampirkan
 * berkas (BA termin `signed_minutes` dan berkas invoice
 * `invoice_document`), ubah info faktur pajak, dan batalkan
 * draft, dan submit approval bernomor (Task 3) — semuanya
 * memanggil InvoiceService.
 */
class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('attach_signed_minutes')
                ->label('Lampirkan BA termin')
                ->form([
                    FileUpload::make('file')
                        ->label('File BA termin bertanda tangan')
                        ->disk('s3')
                        ->storeFileNamesIn('file_names')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(20480)
                        ->required(),
                    TextInput::make('issuer')
                        ->label('Penerbit / penanda tangan')
                        ->nullable()
                        ->maxLength(255),
                ])
                ->visible(fn (): bool => $this->canAttachBerkas())
                ->action(function (array $data): void {
                    $this->runAttachBerkas('signed_minutes', $data);
                }),
            Action::make('attach_invoice_document')
                ->label('Lampirkan berkas invoice')
                ->form([
                    FileUpload::make('file')
                        ->label('File berkas invoice')
                        ->disk('s3')
                        ->storeFileNamesIn('file_names')
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(20480)
                        ->required(),
                    TextInput::make('issuer')
                        ->label('Penerbit berkas')
                        ->nullable()
                        ->maxLength(255),
                ])
                ->visible(fn (): bool => $this->canAttachBerkas())
                ->action(function (array $data): void {
                    $this->runAttachBerkas('invoice_document', $data);
                }),
            Action::make('update_tax_info')
                ->label('Ubah info faktur pajak')
                ->form([
                    TextInput::make('tax_invoice_number')
                        ->label('Nomor faktur pajak')
                        ->nullable()
                        ->maxLength(255),
                    DatePicker::make('tax_invoice_date')
                        ->label('Tanggal faktur pajak')
                        ->nullable(),
                ])
                ->fillForm(function (): array {
                    $record = $this->record instanceof Invoice ? $this->record : null;

                    return [
                        'tax_invoice_number' => $record?->tax_invoice_number,
                        'tax_invoice_date' => $record?->tax_invoice_date?->format('Y-m-d'),
                    ];
                })
                ->visible(fn (): bool => $this->canUpdateTaxInfo())
                ->action(function (array $data): void {
                    $this->runUpdateTaxInfo($data);
                }),
            Action::make('cancel_draft')
                ->label('Batalkan draft')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canCancelDraft())
                ->action(function (): void {
                    $this->runCancelDraft();
                }),
            Action::make('submit')
                ->label('Ajukan persetujuan termin')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canSubmitApproval())
                ->action(function (): void {
                    $this->runSubmitApproval();
                }),
        ];
    }

    /**
     * Lampiran berkas gate hanya pada status attachable
     * (Draft/Rejected/Submitted/Approved) oleh aktor yang boleh
     * update record (policy menutup proyek Closed dan menuntut
     * scope strict).
     */
    private function canAttachBerkas(): bool
    {
        $user = auth()->user();

        return $this->record instanceof Invoice
            && in_array($this->record->status, [
                Invoice::STATUS_DRAFT, Invoice::STATUS_REJECTED,
                Invoice::STATUS_SUBMITTED, Invoice::STATUS_APPROVED,
            ], true)
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    private function canUpdateTaxInfo(): bool
    {
        return $this->canAttachBerkas();
    }

    private function canCancelDraft(): bool
    {
        $user = auth()->user();

        return $this->record instanceof Invoice
            && $this->record->status === Invoice::STATUS_DRAFT
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    /**
     * Pengajuan approval hanya pada Draft/Rejected oleh aktor
     * yang boleh update record DAN lolos gerbang pengajuan umum
     * ApprovalRequestPolicy::submit untuk subject_key `invoice`;
     * service memeriksa ulang semuanya (termasuk periode dan
     * rantai) sebelum nomor dialokasikan.
     */
    private function canSubmitApproval(): bool
    {
        $user = auth()->user();

        return $this->record instanceof Invoice
            && in_array($this->record->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_REJECTED], true)
            && $user instanceof User
            && $user->can('update', $this->record)
            && app(ApprovalRequestPolicy::class)->submit($user, 'invoice');
    }

    /**
     * Aksi lampirkan berkas: file dari form aksi dilewatkan ke
     * InvoiceService::attachBerkas lewat normalisasi upload pola
     * ViewMaterialApproval (streaming temp, temp dibersihkan
     * sesudah service selesai — bukan sebelum attach sukses;
     * cleanup kunci kanonis bila attach() gagal adalah tanggung
     * jawab service). Metadata tampilan diisi saveQuietly dalam
     * cakupan try yang sama.
     *
     * @param  array<string, mixed>  $data
     */
    private function runAttachBerkas(string $type, array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof Invoice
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
            $attachment = app(InvoiceService::class)->attachBerkas(
                (int) $this->record->getKey(),
                $type,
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
                $attachment->forceFill($metadata);
                $attachment->saveQuietly();
            }

            Notification::make()
                ->title('Berkas termin berhasil dilampirkan.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data berkas termin tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(InvoiceResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Invoice termin tidak ditemukan.')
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
     * Aksi ubah info faktur pajak: delegasikan ke
     * InvoiceService::updateTaxInfo; gerbang UI policy diperiksa
     * ulang di handler sebelum service dipanggil.
     *
     * @param  array<string, mixed>  $data
     */
    private function runUpdateTaxInfo(array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof Invoice
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        try {
            app(InvoiceService::class)->updateTaxInfo(
                (int) $this->record->getKey(),
                [
                    'tax_invoice_number' => $data['tax_invoice_number'] ?? null,
                    'tax_invoice_date' => InvoiceResource::normalizeFormDate($data['tax_invoice_date'] ?? null),
                ],
                $actor,
            );

            Notification::make()
                ->title('Info faktur pajak berhasil diubah.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data faktur pajak tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(InvoiceResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Invoice termin tidak ditemukan.')
                ->danger()
                ->send();
        }
    }

    /**
     * Aksi batalkan draft: delegasikan ke
     * InvoiceService::cancelDraft (status Cancelled + satu audit
     * manual `cancelled`).
     */
    private function runCancelDraft(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof Invoice
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        try {
            app(InvoiceService::class)->cancelDraft((int) $this->record->getKey(), $actor);

            Notification::make()
                ->title('Draft termin berhasil dibatalkan.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data termin tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(InvoiceResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Invoice termin tidak ditemukan.')
                ->danger()
                ->send();
        }
    }

    /**
     * Aksi submit approval: delegasikan ke
     * InvoiceService::submitForApproval (alokasi nomor P-12 +
     * pengajuan approval dalam satu transaksi tulis); gerbang
     * UI diperiksa ulang di handler sebelum service dipanggil.
     */
    private function runSubmitApproval(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof Invoice
            || ! $actor->can('update', $this->record)
            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'invoice')) {
            abort(403);
        }

        try {
            app(InvoiceService::class)->submitForApproval((int) $this->record->getKey(), $actor);

            Notification::make()
                ->title('Invoice berhasil diajukan untuk persetujuan.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data termin tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(InvoiceResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Invoice termin tidak ditemukan.')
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
                    'file' => ['File berkas wajib diunggah.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-invoice-berkas-');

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
            'file' => ['File berkas wajib diunggah.'],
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
