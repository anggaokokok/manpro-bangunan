<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleTaskResource;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditScheduleTask extends EditRecord
{
    protected static string $resource = ScheduleTaskResource::class;

    /**
     * Satu-satunya pengubah task dari UI: handleRecordUpdate
     * memanggil ScheduleService::updateTask. Field proyek
     * tampil disabled pada edit dan tidak ikut diubah service.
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
            return app(ScheduleService::class)->updateTask((int) $record->getKey(), $data, $actor);
        } catch (DomainException $e) {
            throw ScheduleTaskResource::mapDomainExceptionToValidation($e);
        }
    }
}
