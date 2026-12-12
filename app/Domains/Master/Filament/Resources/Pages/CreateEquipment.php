<?php

namespace App\Domains\Master\Filament\Resources\Pages;

use App\Domains\Master\Filament\Resources\EquipmentResource;
use App\Domains\Master\Models\User;
use Filament\Resources\Pages\CreateRecord;

class CreateEquipment extends CreateRecord
{
    protected static string $resource = EquipmentResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = EquipmentResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
