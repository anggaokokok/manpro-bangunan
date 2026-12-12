<?php

namespace App\Domains\Platform\Approvals\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Filament\Resources\ApprovalDelegationResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditApprovalDelegation extends EditRecord
{
    protected static string $resource = ApprovalDelegationResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = ApprovalDelegationResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
