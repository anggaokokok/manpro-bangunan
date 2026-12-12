<?php

namespace App\Domains\Platform\Approvals\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Filament\Resources\ApprovalChainConfigResource;
use Filament\Resources\Pages\CreateRecord;

class CreateApprovalChainConfig extends CreateRecord
{
    protected static string $resource = ApprovalChainConfigResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = ApprovalChainConfigResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
