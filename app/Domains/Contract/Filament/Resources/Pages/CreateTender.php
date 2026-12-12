<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\TenderResource;
use App\Domains\Contract\Services\TenderService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateTender extends CreateRecord
{
    protected static string $resource = TenderResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = TenderResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }

    /**
     * Satu-satunya pembuat tender dari UI: handleRecordCreation
     * memanggil TenderService::create dengan $data yang sama,
     * termasuk repeater peserta awal sebagai `participants`
     * (peserta awal tidak ditulis langsung oleh repeater relasi).
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $data = TenderResource::forceScopeForBoundActor($data, $actor);

        try {
            return app(TenderService::class)->create($data, $actor);
        } catch (DomainException $e) {
            throw TenderResource::mapDomainExceptionToValidation($e);
        }
    }
}
