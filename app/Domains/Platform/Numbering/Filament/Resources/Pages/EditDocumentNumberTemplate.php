<?php

namespace App\Domains\Platform\Numbering\Filament\Resources\Pages;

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
}
