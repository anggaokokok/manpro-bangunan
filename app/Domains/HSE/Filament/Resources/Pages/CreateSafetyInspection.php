<?php

namespace App\Domains\HSE\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\HSE\Filament\Resources\SafetyInspectionResource;
use App\Domains\HSE\Services\SafetyInspectionService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateSafetyInspection extends CreateRecord
{
    protected static string $resource = SafetyInspectionResource::class;

    /**
     * Satu-satunya pencatat inspeksi K3 dari UI: handleRecordCreation
     * memanggil SafetyInspectionService::create. Form UI tidak pernah menulis model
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
            return app(SafetyInspectionService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'inspection_date' => SafetyInspectionResource::normalizeFormDate($data['inspection_date'] ?? null),
                'inspected_by' => $data['inspected_by'] ?? null,
                'location' => $data['location'] ?? null,
                'findings' => $data['findings'] ?? null,
                'follow_up_notes' => $data['follow_up_notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw SafetyInspectionResource::mapDomainExceptionToValidation($e);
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
