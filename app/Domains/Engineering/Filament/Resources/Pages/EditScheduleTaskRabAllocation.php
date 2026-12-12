<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleTaskRabAllocationResource;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditScheduleTaskRabAllocation extends EditRecord
{
    protected static string $resource = ScheduleTaskRabAllocationResource::class;

    /**
     * Satu-satunya pengubah alokasi dari UI: handleRecordUpdate
     * memanggil ScheduleCurveService::updateAllocation. Field
     * task/item tampil disabled pada edit dan tidak ikut diubah
     * service; penghapusan lewat aksi tabel remove.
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
            return app(ScheduleCurveService::class)->updateAllocation(
                (int) $record->getKey(),
                (string) $data['allocated_weight_percent'],
                $actor,
            );
        } catch (DomainException $e) {
            throw ScheduleTaskRabAllocationResource::mapDomainExceptionToValidation($e);
        }
    }
}
