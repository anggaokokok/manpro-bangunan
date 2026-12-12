<?php

namespace App\Domains\Master\Filament\Resources\Pages;

use App\Domains\Master\Filament\Resources\UnitResource;
use App\Domains\Master\Models\User;
use Filament\Resources\Pages\CreateRecord;

class CreateUnit extends CreateRecord
{
    protected static string $resource = UnitResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = UnitResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
