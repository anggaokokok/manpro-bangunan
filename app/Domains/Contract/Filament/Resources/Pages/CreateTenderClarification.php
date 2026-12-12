<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\TenderClarificationResource;
use App\Domains\Contract\Services\TenderService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateTenderClarification extends CreateRecord
{
    protected static string $resource = TenderClarificationResource::class;

    /**
     * Satu-satunya pembuat klarifikasi dari UI: handleRecordCreation
     * memanggil TenderService::addClarification — bukan tulis model
     * langsung. tender_id menjadi parameter service tersendiri;
     * company/branch diturunkan service dari tender.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $tenderId = (int) ($data['tender_id'] ?? 0);
        unset($data['tender_id']);

        try {
            return app(TenderService::class)->addClarification($tenderId, $data, $actor);
        } catch (DomainException $e) {
            throw TenderClarificationResource::mapDomainExceptionToValidation($e);
        }
    }
}
