<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Quality\Filament\Resources\NonConformanceResource;
use Filament\Resources\Pages\ViewRecord;

class ViewNonConformance extends ViewRecord
{
    protected static string $resource = NonConformanceResource::class;
}
