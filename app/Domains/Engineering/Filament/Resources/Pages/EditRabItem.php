<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\RabItemResource;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditRabItem extends EditRecord
{
    protected static string $resource = RabItemResource::class;

    /**
     * Satu-satunya pengubah item dari UI: handleRecordUpdate
     * memanggil RabRevisionService::updateItem. Field revisi
     * tampil disabled pada edit dan tidak ikut diubah service;
     * tidak ada DeleteAction — penghapusan dari revisi lewat
     * aksi tabel remove.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(RabRevisionService::class)->updateItem((int) $record->getKey(), $data, $actor);
        } catch (DomainException $e) {
            throw RabItemResource::mapDomainExceptionToValidation($e);
        }
    }
}
