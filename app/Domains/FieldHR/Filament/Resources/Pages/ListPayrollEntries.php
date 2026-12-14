<?php

namespace App\Domains\FieldHR\Filament\Resources\Pages;

use App\Domains\FieldHR\Filament\Resources\PayrollEntryResource;
use Filament\Resources\Pages\ListRecords;

class ListPayrollEntries extends ListRecords
{
    protected static string $resource = PayrollEntryResource::class;
}
