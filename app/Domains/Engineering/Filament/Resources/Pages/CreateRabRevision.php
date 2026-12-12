<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\RabRevisionResource;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateRabRevision extends CreateRecord
{
    protected static string $resource = RabRevisionResource::class;

    /**
     * Satu-satunya pembuat revisi dari UI: handleRecordCreation
     * memanggil RabRevisionService::createDraft (proyek + title +
     * kontrak opsional snapshot). Nomor revisi, scope, dan status
     * awal seluruhnya ditentukan service.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $contractId = array_key_exists('contract_id', $data) && $data['contract_id'] !== null && $data['contract_id'] !== ''
            ? (int) $data['contract_id']
            : null;

        try {
            return app(RabRevisionService::class)->createDraft(
                (int) $data['project_id'],
                (string) $data['title'],
                $actor,
                $contractId,
            );
        } catch (DomainException $e) {
            throw RabRevisionResource::mapDomainExceptionToValidation($e);
        }
    }
}
