<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\ProjectCorrespondenceResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProjectCorrespondences extends ListRecords
{
    protected static string $resource = ProjectCorrespondenceResource::class;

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
