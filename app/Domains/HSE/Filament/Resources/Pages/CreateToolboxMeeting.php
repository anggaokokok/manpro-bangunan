<?php

namespace App\Domains\HSE\Filament\Resources\Pages;

use App\Domains\HSE\Filament\Resources\ToolboxMeetingResource;
use App\Domains\HSE\Services\ToolboxMeetingService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateToolboxMeeting extends CreateRecord
{
    protected static string $resource = ToolboxMeetingResource::class;

    /**
     * Satu-satunya pencatat toolbox meeting dari UI:
     * handleRecordCreation memanggil
     * ToolboxMeetingService::create. Form UI tidak pernah
     * menulis model langsung.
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
            return app(ToolboxMeetingService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'meeting_date' => ToolboxMeetingResource::normalizeFormDate($data['meeting_date'] ?? null),
                'led_by' => $data['led_by'] ?? null,
                'topic' => $data['topic'] ?? null,
                'notes' => $data['notes'] ?? null,
                'ppe_check_notes' => $data['ppe_check_notes'] ?? null,
                'attendees_notes' => $data['attendees_notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw ToolboxMeetingResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum tulis apa pun; tampilkan sebagai error field,
            // bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }
}
