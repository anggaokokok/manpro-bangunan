<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\MaterialApprovalResource;
use App\Domains\Procurement\Services\MaterialApprovalService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateMaterialApproval extends CreateRecord
{
    protected static string $resource = MaterialApprovalResource::class;

    /**
     * Satu-satunya pembuat submittal material dari UI:
     * handleRecordCreation memanggil MaterialApprovalService::create;
     * service memeriksa ulang scope strict/Closed/material usable/
     * RabItem/baris MRQ sebelum menulis apa pun. Nilai form tidak
     * pernah diisi langsung ke model.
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
            return app(MaterialApprovalService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'material_id' => $data['material_id'] ?? null,
                'rab_item_id' => isset($data['rab_item_id']) && $data['rab_item_id'] !== '' ? $data['rab_item_id'] : null,
                'purchase_request_line_id' => isset($data['purchase_request_line_id']) && $data['purchase_request_line_id'] !== '' ? $data['purchase_request_line_id'] : null,
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw MaterialApprovalResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum menulis apa pun; tampilkan sebagai error
            // field, bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }
}
