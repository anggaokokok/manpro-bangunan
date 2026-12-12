<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\OpnamePeriodResource;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateOpnamePeriod extends CreateRecord
{
    protected static string $resource = OpnamePeriodResource::class;

    /**
     * Satu-satunya pembuat kelompok opname dari UI:
     * handleRecordCreation memanggil OpnamePeriodService::
     * create; service memeriksa ulang scope strict/Closed/
     * tanggal ketat/overlap sebelum nomor dialokasikan.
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
            return app(OpnamePeriodService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'period_type' => $data['period_type'] ?? null,
                'period_start' => OpnamePeriodResource::normalizeFormDate($data['period_start'] ?? null),
                'period_end' => OpnamePeriodResource::normalizeFormDate($data['period_end'] ?? null),
            ], $actor);
        } catch (DomainException $e) {
            throw OpnamePeriodResource::mapDomainExceptionToValidation($e);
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
