<?php

namespace App\Domains\Finance\Filament\Resources\Pages;

use App\Domains\Finance\Filament\Resources\FinancialTransactionResource;
use Filament\Resources\Pages\ViewRecord;

class ViewFinancialTransaction extends ViewRecord
{
    protected static string $resource = FinancialTransactionResource::class;
}
