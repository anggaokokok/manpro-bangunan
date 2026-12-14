<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Quality\Filament\Resources\NonConformanceResource;
use Filament\Resources\Pages\ListRecords;

class ListNonConformances extends ListRecords
{
    protected static string $resource = NonConformanceResource::class;
}
