<?php

namespace App\Domains\Platform\Approvals\Filament\Resources\Pages;

use App\Domains\Platform\Approvals\Filament\Resources\ApprovalDelegationResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListApprovalDelegations extends ListRecords
{
    protected static string $resource = ApprovalDelegationResource::class;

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
