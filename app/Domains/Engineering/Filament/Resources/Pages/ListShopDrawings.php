<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ShopDrawingResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListShopDrawings extends ListRecords
{
    protected static string $resource = ShopDrawingResource::class;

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
