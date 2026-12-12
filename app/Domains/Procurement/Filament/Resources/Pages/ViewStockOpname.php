<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\StockOpnameResource;
use App\Domains\Procurement\Models\StockOpname;
use App\Domains\Procurement\Services\StockOpnameService;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman view opname: infolist header + baris (dari
 * StockOpnameResource::infolist) dengan aksi header `finalize`
 * yang memanggil StockOpnameService. Tidak ada aksi approve:
 * opname stok bukan subjek ApprovalService. Aksi hanya tampil bila
 * Draft + aktor boleh update record (policy: permission update +
 * scope strict + proyek bukan Closed); service memeriksa ulang
 * semuanya. Adjustment stok terbit hanya lewat service.
 */
class ViewStockOpname extends ViewRecord
{
    protected static string $resource = StockOpnameResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('finalize')
                ->label('Finalisasi opname')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canModifyDraft())
                ->action(function (): void {
                    $this->runFinalize();
                }),
        ];
    }

    /**
     * Finalize hanya pada opname Draft oleh aktor yang boleh
     * update record.
     */
    private function canModifyDraft(): bool
    {
        $user = auth()->user();

        return $this->record instanceof StockOpname
            && $this->record->status === StockOpname::STATUS_DRAFT
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    /**
     * Aksi finalize: delegasikan ke StockOpnameService::finalize;
     * gerbang UI policy diperiksa ulang di handler sebelum service
     * dipanggil. Stok disesuaikan hanya lewat service.
     */
    private function runFinalize(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof StockOpname
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        try {
            app(StockOpnameService::class)->finalize(
                (int) $this->record->getKey(),
                $actor,
            );

            Notification::make()
                ->title('Opname berhasil difinalisasi; stok telah disesuaikan.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data opname tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(StockOpnameResource::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Opname tidak ditemukan.')
                ->danger()
                ->send();
        }
    }
}
