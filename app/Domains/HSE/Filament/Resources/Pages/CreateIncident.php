<?php

namespace App\Domains\HSE\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\HSE\Filament\Resources\IncidentResource;
use App\Domains\HSE\Services\IncidentService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateIncident extends CreateRecord
{
    protected static string $resource = IncidentResource::class;

    /**
     * Satu-satunya pencatat insiden K3 dari UI: handleRecordCreation
     * memanggil IncidentService::create. Form UI tidak pernah menulis model
     * langsung.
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
            return app(IncidentService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'incident_date' => IncidentResource::normalizeFormDate($data['incident_date'] ?? null),
                'incident_type' => $data['incident_type'] ?? null,
                'severity' => $data['severity'] ?? null,
                'description' => $data['description'] ?? null,
                'reported_by' => $data['reported_by'] ?? null,
                'follow_up_notes' => $data['follow_up_notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw IncidentResource::mapDomainExceptionToValidation($e);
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
