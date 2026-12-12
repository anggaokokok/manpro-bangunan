<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\PurchaseOrderResource;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Services\PurchaseOrderService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view PO: infolist header + baris (dari
 * PurchaseOrderResource::infolist) dengan aksi header `issue`
 * (hanya Draft) dan `cancel` (Draft/Issued), keduanya memanggil
 * PurchaseOrderService lewat PurchaseOrderResource::runTransition.
 * Aksi hanya tampil bila aktor boleh update record (policy:
 * permission update + scope strict + proyek bukan Closed);
 * service memeriksa ulang semuanya sebelum tulis/penomoran.
 */
class ViewPurchaseOrder extends ViewRecord
{
    protected static string $resource = PurchaseOrderResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('issue')
                ->label('Terbitkan')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canIssue())
                ->action(function (): void {
                    $this->runIssue();
                }),
            Action::make('cancel')
                ->label('Batalkan')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canCancel())
                ->action(function (): void {
                    $this->runCancel();
                }),
        ];
    }

    private function canIssue(): bool
    {
        $user = auth()->user();

        return $this->record instanceof PurchaseOrder
            && $this->record->status === PurchaseOrder::STATUS_DRAFT
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    private function canCancel(): bool
    {
        $user = auth()->user();

        return $this->record instanceof PurchaseOrder
            && in_array($this->record->status, [
                PurchaseOrder::STATUS_DRAFT,
                PurchaseOrder::STATUS_ISSUED,
            ], true)
            && $user instanceof User
            && $user->can('update', $this->record);
    }

    private function runIssue(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof PurchaseOrder
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        $recordId = (int) $this->record->getKey();

        PurchaseOrderResource::runTransition(
            static fn (): PurchaseOrder => app(PurchaseOrderService::class)
                ->issue($recordId, $actor),
            'PO berhasil diterbitkan.',
        );
    }

    private function runCancel(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User
            || ! $this->record instanceof PurchaseOrder
            || ! $actor->can('update', $this->record)) {
            abort(403);
        }

        $recordId = (int) $this->record->getKey();

        PurchaseOrderResource::runTransition(
            static fn (): PurchaseOrder => app(PurchaseOrderService::class)
                ->cancel($recordId, $actor),
            'PO berhasil dibatalkan.',
        );
    }
}
