<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\FieldSyncConflictResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view konflik sinkronisasi: infolist header +
 * ringkasan payload (dari FieldSyncConflictResource::
 * infolist) dengan aksi header resolve yang sama dengan
 * aksi tabel — penandaan selesai lewat FieldSyncService,
 * tanpa mutasi data lapangan.
 */
class ViewFieldSyncConflict extends ViewRecord
{
    protected static string $resource = FieldSyncConflictResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            FieldSyncConflictResource::resolveAction(),
        ];
    }
}
