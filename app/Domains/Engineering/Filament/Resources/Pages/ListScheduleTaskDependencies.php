<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleTaskDependencyResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListScheduleTaskDependencies extends ListRecords
{
    protected static string $resource = ScheduleTaskDependencyResource::class;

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
