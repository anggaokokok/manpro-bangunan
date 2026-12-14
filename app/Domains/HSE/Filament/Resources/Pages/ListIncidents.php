<?php

namespace App\Domains\HSE\Filament\Resources\Pages;

use App\Domains\HSE\Filament\Resources\IncidentResource;
use Filament\Resources\Pages\ListRecords;

class ListIncidents extends ListRecords
{
    protected static string $resource = IncidentResource::class;
}
