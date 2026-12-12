<?php

namespace App\Domains\Platform\Periods\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Filament\Resources\ProjectPeriodResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProjectPeriod extends EditRecord
{
    protected static string $resource = ProjectPeriodResource::class;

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
            $data = ProjectPeriodResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}
