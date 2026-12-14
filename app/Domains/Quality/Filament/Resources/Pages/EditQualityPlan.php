<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\QualityPlanResource;
use App\Domains\Quality\Services\QualityPlanService;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit rencana mutu: handleRecordUpdate memanggil
 * QualityPlanService::update. Field proyek tampil disabled dan
 * tidak ikut diubah service. Nilai form tidak pernah diisi
 * langsung ke model.
 */
class EditQualityPlan extends EditRecord
{
    protected static string $resource = QualityPlanResource::class;

    /**
     * Satu-satunya pengubah rencana mutu dari UI.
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
            return app(QualityPlanService::class)->update((int) $record->getKey(), [
                'title' => $data['title'] ?? null,
                'rab_item_id' => $data['rab_item_id'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw QualityPlanResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'title' => ['Rencana mutu tidak ditemukan.'],
            ]);
        }
    }
}
