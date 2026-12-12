<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\TenderBidResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTenderBids extends ListRecords
{
    protected static string $resource = TenderBidResource::class;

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
