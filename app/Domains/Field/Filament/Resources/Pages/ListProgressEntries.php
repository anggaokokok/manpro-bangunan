<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\ProgressEntryResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProgressEntries extends ListRecords
{
    protected static string $resource = ProgressEntryResource::class;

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
