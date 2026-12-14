<?php

namespace App\Domains\FieldHR\Filament\Resources\Pages;

use App\Domains\FieldHR\Filament\Resources\AttendanceResource;
use Filament\Resources\Pages\ListRecords;

class ListAttendances extends ListRecords
{
    protected static string $resource = AttendanceResource::class;
}
