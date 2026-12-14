<?php

namespace App\Domains\HSE\Filament\Resources\Pages;

use App\Domains\HSE\Filament\Resources\SafetyInspectionResource;
use Filament\Resources\Pages\ListRecords;

class ListSafetyInspections extends ListRecords
{
    protected static string $resource = SafetyInspectionResource::class;
}
