<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Procurement\Filament\Resources\MaterialApprovalResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMaterialApprovals extends ListRecords
{
    protected static string $resource = MaterialApprovalResource::class;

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
