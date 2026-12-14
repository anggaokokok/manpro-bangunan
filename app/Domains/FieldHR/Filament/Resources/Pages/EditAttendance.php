<?php

namespace App\Domains\FieldHR\Filament\Resources\Pages;

use App\Domains\FieldHR\Filament\Resources\AttendanceResource;
use App\Domains\FieldHR\Services\AttendanceService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class EditAttendance extends EditRecord
{
    protected static string $resource = AttendanceResource::class;

    /**
     * Satu-satunya pengubah attendance dari UI:
     * handleRecordUpdate memanggil AttendanceService::update
     * (validasi sama dengan create; recorded_by tidak
     * berubah). Form UI tidak pernah menulis model langsung.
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
            return app(AttendanceService::class)->update((int) $record->getKey(), [
                'project_id' => $data['project_id'] ?? null,
                'work_date' => AttendanceResource::normalizeFormDate($data['work_date'] ?? null),
                'status' => $data['status'] ?? null,
                'worker_id' => $data['worker_id'] ?? null,
                'subcontractor_id' => $data['subcontractor_id'] ?? null,
                'headcount' => $data['headcount'] ?? null,
                'trade' => $data['trade'] ?? null,
                'daily_report_id' => $data['daily_report_id'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw AttendanceResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'project_id' => ['Attendance atau proyek tidak ditemukan.'],
            ]);
        }
    }
}
