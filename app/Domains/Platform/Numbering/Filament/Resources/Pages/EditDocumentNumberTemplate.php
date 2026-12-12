<?php

namespace App\Domains\Platform\Numbering\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Filament\Resources\DocumentNumberTemplateResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDocumentNumberTemplate extends EditRecord
{
    protected static string $resource = DocumentNumberTemplateResource::class;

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
            $data = DocumentNumberTemplateResource::forceCompanyForBoundActor($data, $actor);
        }

        return $data;
    }
}
