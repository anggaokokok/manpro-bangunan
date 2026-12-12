<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\DocumentTransmittalResource;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Services\DocumentTransmittalService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman view transmittal: infolist header + baris dokumen
 * (dari DocumentTransmittalResource::infolist) dengan aksi
 * tambah/hapus baris khusus Draft yang memanggil
 * DocumentTransmittalService. Aksi lifecycle send/confirm_receipt
 * berada di tabel daftar (brief); tidak ada edit generik di
 * halaman ini.
 */
class ViewDocumentTransmittal extends ViewRecord
{
    protected static string $resource = DocumentTransmittalResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('add_line')
                ->label('Tambah dokumen')
                ->form([
                    Select::make('attachment_id')
                        ->label('Lampiran existing')
                        ->options(fn (): array => $this->addableAttachmentOptions())
                        ->required()
                        ->searchable()
                        ->preload(),
                    Textarea::make('notes')
                        ->label('Catatan baris')
                        ->nullable(),
                ])
                ->visible(fn (): bool => $this->canModifyLines())
                ->action(function (array $data): void {
                    $this->runLineAction(
                        fn (DocumentTransmittalService $service, User $actor, DocumentTransmittal $transmittal) => $service->addLine(
                            (int) $transmittal->getKey(),
                            (int) $data['attachment_id'],
                            $actor,
                            isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                        ),
                        'Dokumen berhasil ditambahkan ke transmittal.',
                    );
                }),
            Action::make('remove_line')
                ->label('Hapus dokumen')
                ->color('danger')
                ->form([
                    Select::make('line_id')
                        ->label('Baris dokumen')
                        ->options(fn (): array => $this->removableLineOptions())
                        ->required()
                        ->searchable()
                        ->preload(),
                ])
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canModifyLines() && $this->record instanceof DocumentTransmittal && $this->record->lines()->exists())
                ->action(function (array $data): void {
                    $this->runLineAction(
                        function (DocumentTransmittalService $service, User $actor, DocumentTransmittal $transmittal) use ($data): void {
                            $service->removeLine((int) $data['line_id'], $actor);
                        },
                        'Dokumen berhasil dihapus dari transmittal.',
                    );
                }),
        ];
    }

    /**
     * Baris hanya dapat diubah selama Draft oleh aktor yang
     * boleh update header (policy menutup proyek Closed).
     */
    private function canModifyLines(): bool
    {
        $user = auth()->user();

        return $this->record instanceof DocumentTransmittal
            && $this->record->status === DocumentTransmittal::STATUS_DRAFT
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    /**
     * Opsi attachment yang dapat ditambahkan saat ini: se-company
     * dengan header, seproyek atau tanpa proyek, dan belum ada
     * barisnya. Service tetap memeriksa ulang semuanya.
     *
     * @return array<int, string>
     */
    private function addableAttachmentOptions(): array
    {
        if (! $this->record instanceof DocumentTransmittal) {
            return [];
        }

        $existingAttachmentIds = $this->record->lines()->pluck('document_attachment_id')->all();
        $projectId = (int) $this->record->project_id;

        return DocumentAttachment::query()
            ->where('company_id', (int) $this->record->company_id)
            ->where(static function ($query) use ($existingAttachmentIds, $projectId): void {
                $query->whereNull('project_id')
                    ->orWhere('project_id', $projectId);

                if ($existingAttachmentIds !== []) {
                    $query->whereNotIn('id', $existingAttachmentIds);
                }
            })
            ->orderBy('register_number')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (DocumentAttachment $attachment): array => [
                (int) $attachment->id => DocumentTransmittalResource::attachmentOptionLabel($attachment),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function removableLineOptions(): array
    {
        if (! $this->record instanceof DocumentTransmittal) {
            return [];
        }

        return $this->record->lines()->with('attachment')->get()
            ->mapWithKeys(static fn ($line): array => [
                (int) $line->id => $line->attachment !== null
                    ? DocumentTransmittalResource::attachmentOptionLabel($line->attachment)
                    : 'Baris #'.$line->id,
            ])
            ->all();
    }

    /**
     * Jalankan mutasi baris lewat service dengan gerbang policy
     * per record di dalam aksi; kegagalan bisnis menjadi
     * notifikasi, bukan HTTP 500 (pola resource lain).
     */
    private function runLineAction(callable $action, string $successMessage): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof DocumentTransmittal
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        try {
            $action(app(DocumentTransmittalService::class), $actor, $this->record);
            Notification::make()
                ->title($successMessage)
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data transmittal tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(DocumentTransmittalResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Lampiran tidak ditemukan.')
                ->danger()
                ->send();
        }
    }
}
