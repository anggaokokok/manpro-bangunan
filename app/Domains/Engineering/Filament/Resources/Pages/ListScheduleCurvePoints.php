<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\ScheduleCurvePointResource;
use Filament\Resources\Pages\ListRecords;

class ListScheduleCurvePoints extends ListRecords
{
    protected static string $resource = ScheduleCurvePointResource::class;
}
