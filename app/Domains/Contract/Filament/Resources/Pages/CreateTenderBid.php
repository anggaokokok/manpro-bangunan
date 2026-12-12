<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\TenderBidResource;
use App\Domains\Contract\Services\TenderService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateTenderBid extends CreateRecord
{
    protected static string $resource = TenderBidResource::class;

    /**
     * Satu-satunya pembuat bid dari UI: handleRecordCreation
     * memanggil TenderService::submitBid — bukan tulis model
     * langsung. participant_id menjadi parameter service tersendiri;
     * company/branch/tender_id diturunkan service dari tender induk
     * peserta.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $participantId = (int) ($data['participant_id'] ?? 0);
        unset($data['participant_id']);

        try {
            return app(TenderService::class)->submitBid($participantId, $data, $actor);
        } catch (DomainException $e) {
            throw TenderBidResource::mapDomainExceptionToValidation($e);
        }
    }
}
