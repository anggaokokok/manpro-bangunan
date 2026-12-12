<?php

namespace App\Domains\Platform\Periods\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Filament\Resources\ProjectPeriodResource;
use Filament\Resources\Pages\CreateRecord;

class CreateProjectPeriod extends CreateRecord
{
    protected static string $resource = ProjectPeriodResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = ProjectPeriodResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
