<?php

namespace App\Domains\Master\Filament\Resources\Pages;

use App\Domains\Master\Filament\Resources\MaterialCategoryResource;
use App\Domains\Master\Models\User;
use Filament\Resources\Pages\CreateRecord;

class CreateMaterialCategory extends CreateRecord
{
    protected static string $resource = MaterialCategoryResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = MaterialCategoryResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
