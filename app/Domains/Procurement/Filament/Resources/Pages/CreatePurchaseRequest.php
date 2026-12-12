<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\PurchaseRequestResource;
use App\Domains\Procurement\Services\PurchaseRequestService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreatePurchaseRequest extends CreateRecord
{
    protected static string $resource = PurchaseRequestResource::class;

    /**
     * Satu-satunya pembuat MRQ dari UI: handleRecordCreation
     * memanggil PurchaseRequestService::create. Repeater `lines`
     * pada form diteruskan apa adanya sebagai daftar baris;
     * service memeriksa ulang scope/Closed/baris sebelum nomor
     * dialokasikan. Nilai form tidak pernah diisi langsung ke
     * model.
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
            return app(PurchaseRequestService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'lines' => PurchaseRequestResource::mapFormLines($data['lines'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw PurchaseRequestResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum nomor dialokasikan; tampilkan sebagai error
            // field, bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }
}
