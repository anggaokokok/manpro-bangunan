<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\DocumentRegisterResource;
use Filament\Resources\Pages\ListRecords;

class ListDocumentRegister extends ListRecords
{
    protected static string $resource = DocumentRegisterResource::class;
}
