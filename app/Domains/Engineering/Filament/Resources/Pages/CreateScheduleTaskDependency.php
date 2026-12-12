<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleTaskDependencyResource;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateScheduleTaskDependency extends CreateRecord
{
    protected static string $resource = ScheduleTaskDependencyResource::class;

    /**
     * Satu-satunya pembuat dependensi dari UI:
     * handleRecordCreation memanggil
     * ScheduleService::addDependency dengan urutan argumen
     * brief (successor, predecessor, type, lag). Validasi
     * lintas-proyek/se-revisi dan tipe tetap di service;
     * siklus bukan urusan halaman ini (CPM Task 8).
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
            return app(ScheduleService::class)->addDependency(
                (int) $data['successor_task_id'],
                (int) $data['predecessor_task_id'],
                (string) $data['type'],
                (int) ($data['lag_days'] ?? 0),
                $actor,
            );
        } catch (DomainException $e) {
            throw ScheduleTaskDependencyResource::mapDomainExceptionToValidation($e);
        }
    }
}
