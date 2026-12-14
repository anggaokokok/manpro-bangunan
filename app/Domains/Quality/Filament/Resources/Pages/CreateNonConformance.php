<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\NonConformanceResource;
use App\Domains\Quality\Services\NonConformanceService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateNonConformance extends CreateRecord
{
    protected static string $resource = NonConformanceResource::class;

    /**
     * Satu-satunya penerbit NCR dari UI: handleRecordCreation
     * memanggil NonConformanceService::create. Form UI tidak pernah
     * menulis model langsung — nomor `ncr` dialokasikan service lewat
     * DocumentNumberService P-12 (P-12: validasi penuh lebih dulu,
     * alokasi sebelum transaksi penulis).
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
            return app(NonConformanceService::class)->create([
                'rab_item_id' => $data['rab_item_id'] ?? null,
                'progress_entry_id' => $data['progress_entry_id'] ?? null,
                'quality_inspection_id' => $data['quality_inspection_id'] ?? null,
                'lab_test_id' => $data['lab_test_id'] ?? null,
                'reported_date' => NonConformanceResource::normalizeFormDate($data['reported_date'] ?? null),
                'description' => $data['description'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw NonConformanceResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek RabItem terarsip atau tidak ada: lookup service
            // menolak sebelum tulis apa pun; tampilkan sebagai error
            // field, bukan 404.
            throw ValidationException::withMessages([
                'rab_item_id' => ['Item RAB tidak ditemukan.'],
            ]);
        }
    }
}
