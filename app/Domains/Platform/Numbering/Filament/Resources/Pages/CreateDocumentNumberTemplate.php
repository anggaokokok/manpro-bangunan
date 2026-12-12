<?php

namespace App\Domains\Platform\Numbering\Filament\Resources\Pages;

use App\Domains\Platform\Numbering\Filament\Resources\DocumentNumberTemplateResource;
use Filament\Resources\Pages\CreateRecord;

class CreateDocumentNumberTemplate extends CreateRecord
{
    protected static string $resource = DocumentNumberTemplateResource::class;
}
