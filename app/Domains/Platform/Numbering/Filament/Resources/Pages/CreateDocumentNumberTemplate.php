<?php

namespace App\Domains\Platform\Numbering\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Filament\Resources\DocumentNumberTemplateResource;
use Filament\Resources\Pages\CreateRecord;

class CreateDocumentNumberTemplate extends CreateRecord
{
    protected static string $resource = DocumentNumberTemplateResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = DocumentNumberTemplateResource::forceCompanyForBoundActor($data, $actor);
        }

        return $data;
    }
}
