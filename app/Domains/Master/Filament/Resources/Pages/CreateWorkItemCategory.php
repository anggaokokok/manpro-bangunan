<?php

namespace App\Domains\Master\Filament\Resources\Pages;

use App\Domains\Master\Filament\Resources\WorkItemCategoryResource;
use App\Domains\Master\Models\User;
use Filament\Resources\Pages\CreateRecord;

class CreateWorkItemCategory extends CreateRecord
{
    protected static string $resource = WorkItemCategoryResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = WorkItemCategoryResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
