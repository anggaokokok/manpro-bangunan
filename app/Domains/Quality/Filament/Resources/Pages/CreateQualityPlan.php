<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\QualityPlanResource;
use App\Domains\Quality\Services\QualityPlanService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateQualityPlan extends CreateRecord
{
    protected static string $resource = QualityPlanResource::class;

    /**
     * Satu-satunya pembuat rencana mutu dari UI:
     * handleRecordCreation memanggil QualityPlanService::create.
     * Nilai form tidak pernah diisi langsung ke model.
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
            return app(QualityPlanService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'rab_item_id' => $data['rab_item_id'] ?? null,
                'title' => $data['title'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw QualityPlanResource::mapDomainExceptionToValidation($e);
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
