<?php

namespace App\Domains\HSE\Filament\Resources\Pages;

use App\Domains\HSE\Filament\Resources\ToolboxMeetingResource;
use Filament\Resources\Pages\ListRecords;

class ListToolboxMeetings extends ListRecords
{
    protected static string $resource = ToolboxMeetingResource::class;
}
