<?php

namespace App\Domains\Platform\Approvals\Filament\Resources\Pages;

use App\Domains\Platform\Approvals\Filament\Resources\ApprovalChainConfigResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListApprovalChainConfigs extends ListRecords
{
    protected static string $resource = ApprovalChainConfigResource::class;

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
