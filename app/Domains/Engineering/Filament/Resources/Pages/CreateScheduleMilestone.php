<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleMilestoneResource;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateScheduleMilestone extends CreateRecord
{
    protected static string $resource = ScheduleMilestoneResource::class;

    /**
     * Satu-satunya pembuat milestone dari UI:
     * handleRecordCreation memanggil
     * ScheduleService::createMilestone (penanda tanggal murni,
     * tanpa aksi CPM apa pun).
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
            return app(ScheduleService::class)->createMilestone(
                (int) $data['project_id'],
                $data,
                $actor,
            );
        } catch (DomainException $e) {
            throw ScheduleMilestoneResource::mapDomainExceptionToValidation($e);
        }
    }
}
