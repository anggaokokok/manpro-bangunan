<?php

namespace App\Domains\Platform\Periods\Filament\Resources\Pages;

use App\Domains\Platform\Periods\Filament\Resources\ProjectPeriodResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProjectPeriods extends ListRecords
{
    protected static string $resource = ProjectPeriodResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
