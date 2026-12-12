<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleTaskRabAllocationResource;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateScheduleTaskRabAllocation extends CreateRecord
{
    protected static string $resource = ScheduleTaskRabAllocationResource::class;

    /**
     * Satu-satunya pembuat alokasi dari UI:
     * handleRecordCreation memanggil
     * ScheduleCurveService::addAllocation. Validasi kesamaan
     * revisi/proyek, status Planned task, plafon bobot item,
     * dan scope proyek tetap wewenang service.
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
            return app(ScheduleCurveService::class)->addAllocation(
                (int) $data['schedule_task_id'],
                (int) $data['rab_item_id'],
                (string) $data['allocated_weight_percent'],
                $actor,
            );
        } catch (DomainException $e) {
            throw ScheduleTaskRabAllocationResource::mapDomainExceptionToValidation($e);
        }
    }
}
