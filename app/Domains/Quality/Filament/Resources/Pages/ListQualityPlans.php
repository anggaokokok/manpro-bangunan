<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Quality\Filament\Resources\QualityPlanResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListQualityPlans extends ListRecords
{
    protected static string $resource = QualityPlanResource::class;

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
