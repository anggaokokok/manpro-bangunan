<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\OpnamePeriodResource;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman view kelompok opname: infolist header + entry
 * anggota (dari OpnamePeriodResource::infolist) dengan aksi
 * header `add_entries`/`remove_entries` (select entry;
 * filter presentasi di resource, penegakan di service) dan
 * `submit_approval`, semuanya memanggil OpnamePeriodService.
 * Tidak ada aksi approve/reject di halaman ini: keputusan
 * hanya lewat inbox ApprovalService (handler finalisasi
 * Task 5).
 */
class ViewOpnamePeriod extends ViewRecord
{
    protected static string $resource = OpnamePeriodResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('add_entries')
                ->label('Tambah entry progres')
                ->form([
                    Select::make('progress_entry_ids')
                        ->label('Entry progres layak kelompok')
                        ->options(fn (): array => $this->record instanceof OpnamePeriod
                            ? OpnamePeriodResource::eligibleEntryOptionsForPeriod($this->record)
                            : [])
                        ->multiple()
                        ->required()
                        ->searchable()
                        ->preload()
                        ->helperText('Hanya entry Draft belum berkelompok pada proyek ini, dari laporan Submitted, dengan tanggal dalam rentang periode.'),
                ])
                ->visible(fn (): bool => $this->canEditEntries())
                ->action(function (array $data): void {
                    $this->runAddEntries($data);
                }),
            Action::make('remove_entries')
                ->label('Keluarkan entry')
                ->form([
                    Select::make('progress_entry_ids')
                        ->label('Entry anggota kelompok')
                        ->options(fn (): array => $this->record instanceof OpnamePeriod
                            ? OpnamePeriodResource::memberEntryOptionsForPeriod($this->record)
                            : [])
                        ->multiple()
                        ->required()
                        ->searchable()
                        ->preload(),
                ])
                ->visible(fn (): bool => $this->canEditEntries())
                ->action(function (array $data): void {
                    $this->runRemoveEntries($data);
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
     * Tambah/kurangi entry hanya pada kelompok Draft/Rejected
     * oleh aktor yang boleh update record (policy menutup
     * proyek Closed dan menuntut scope strict).
     */
    private function canEditEntries(): bool
    {
        $user = auth()->user();

        return $this->record instanceof OpnamePeriod
            && in_array($this->record->status, [OpnamePeriod::STATUS_DRAFT, OpnamePeriod::STATUS_REJECTED], true)
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    /**
     * Pengajuan approval hanya pada kelompok Draft/Rejected
     * oleh aktor yang lolos policy submit kelompok
     * (approvals.requests.submit + strict + bukan Closed) DAN
     * gerbang pengajuan umum ApprovalRequestPolicy::submit
     * untuk subject_key ini; service memeriksa ulang semuanya.
     */
    private function canSubmitApproval(): bool
    {
        $user = auth()->user();

        return $this->record instanceof OpnamePeriod
            && in_array($this->record->status, [OpnamePeriod::STATUS_DRAFT, OpnamePeriod::STATUS_REJECTED], true)
            && $user instanceof User
            && $user->can('submit', $this->record)
            && app(ApprovalRequestPolicy::class)->submit($user, 'opname_period');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function runAddEntries(array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof OpnamePeriod
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        $this->runServiceTransition(
            fn (): OpnamePeriod => app(OpnamePeriodService::class)->addEntries(
                (int) $this->record->getKey(),
                $this->entryIdsFromForm($data),
                $actor,
            ),
            'Entry progres berhasil ditambahkan ke kelompok opname.',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function runRemoveEntries(array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof OpnamePeriod
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        $this->runServiceTransition(
            fn (): OpnamePeriod => app(OpnamePeriodService::class)->removeEntries(
                (int) $this->record->getKey(),
                $this->entryIdsFromForm($data),
                $actor,
            ),
            'Entry progres berhasil dikeluarkan dari kelompok opname.',
        );
    }

    private function runSubmitApproval(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof OpnamePeriod
            || ! $actor->can('submit', $this->record)
            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'opname_period')) {
            abort(403);
        }

        $this->runServiceTransition(
            fn (): mixed => app(OpnamePeriodService::class)->submitForApproval(
                (int) $this->record->getKey(),
                $actor,
            ),
            'Kelompok opname berhasil diajukan untuk persetujuan.',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function entryIdsFromForm(array $data): array
    {
        $rawIds = $data['progress_entry_ids'] ?? [];

        if (! is_array($rawIds)) {
            return [];
        }

        $ids = [];

        foreach ($rawIds as $rawId) {
            if (is_numeric($rawId) && (int) $rawId > 0) {
                $ids[] = (int) $rawId;
            }
        }

        return $ids;
    }

    private function runServiceTransition(callable $transition, string $successMessage): void
    {
        try {
            $transition();
            Notification::make()
                ->title($successMessage)
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data kelompok opname tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(OpnamePeriodResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Kelompok atau entry opname tidak ditemukan.')
                ->danger()
                ->send();
        }
    }
}
