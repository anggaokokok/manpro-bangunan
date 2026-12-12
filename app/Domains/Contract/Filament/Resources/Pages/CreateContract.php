<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\ContractResource;
use App\Domains\Contract\Services\ContractService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateContract extends CreateRecord
{
    protected static string $resource = ContractResource::class;

    /**
     * Satu-satunya pembuat kontrak dari UI: handleRecordCreation
     * memanggil ContractService::create dengan $data yang sama,
     * termasuk repeater jaminan awal sebagai `guarantees` (repeater
     * tidak menulis model guarantee langsung). Service menurunkan
     * scope/currency dari proyek dan mengalokasikan nomor sebelum
     * transaksi pembuatannya. DomainException bisnis dipetakan
     * menjadi validation error form.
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
            return app(ContractService::class)->create($data, $actor);
        } catch (DomainException $e) {
            throw ContractResource::mapDomainExceptionToValidation($e);
        }
    }
}
