<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\FieldSyncConflictResource;
use Filament\Resources\Pages\ListRecords;

class ListFieldSyncConflicts extends ListRecords
{
    protected static string $resource = FieldSyncConflictResource::class;
}
