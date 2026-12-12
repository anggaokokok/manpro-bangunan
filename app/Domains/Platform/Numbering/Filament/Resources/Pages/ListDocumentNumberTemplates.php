<?php

namespace App\Domains\Platform\Numbering\Filament\Resources\Pages;

use App\Domains\Platform\Numbering\Filament\Resources\DocumentNumberTemplateResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDocumentNumberTemplates extends ListRecords
{
    protected static string $resource = DocumentNumberTemplateResource::class;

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
