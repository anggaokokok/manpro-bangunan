<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\TechnicalSpecificationResource;
use Filament\Resources\Pages\EditRecord;

class EditTechnicalSpecification extends EditRecord
{
    protected static string $resource = TechnicalSpecificationResource::class;

    /**
     * Form edit tidak dapat mengubah identitas bukti, scope,
     * penautan item/proyek, file, maupun field transisi service:
     * semua kunci sistem dibuang dari payload sebelum disimpan apa
     * pun sumber state-nya (pola EditShopDrawing). Satu-satunya
     * field yang dapat diubah dari UI adalah issuer; perubahan
     * status hanya lewat jalur attachment existing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! array_key_exists('issuer', $data)) {
            return [];
        }

        $issuer = $data['issuer'];

        return [
            'issuer' => $issuer === null || trim((string) $issuer) === ''
                ? null
                : trim((string) $issuer),
        ];
    }
}
