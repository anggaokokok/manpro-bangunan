<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleTaskResource;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateScheduleTask extends CreateRecord
{
    protected static string $resource = ScheduleTaskResource::class;

    /**
     * Satu-satunya pembuat task dari UI: handleRecordCreation
     * memanggil ScheduleService::createTask (scope proyek,
     * duration inklusif, dan validasi tanggal/revisi seluruhnya
     * ditentukan service).
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(ScheduleService::class)->createTask(
                (int) $data['project_id'],
                $data,
                $actor,
            );
        } catch (DomainException $e) {
            throw ScheduleTaskResource::mapDomainExceptionToValidation($e);
        }
    }
}
