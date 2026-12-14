<?php

namespace App\Domains\Finance\Filament\Resources\Pages;

use App\Domains\Finance\Filament\Resources\FinancialTransactionResource;
use Filament\Resources\Pages\ListRecords;

class ListFinancialTransactions extends ListRecords
{
    protected static string $resource = FinancialTransactionResource::class;
}
