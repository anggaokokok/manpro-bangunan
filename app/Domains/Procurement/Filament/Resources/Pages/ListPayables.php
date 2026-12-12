<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Procurement\Filament\Resources\PayableResource;
use Filament\Resources\Pages\ListRecords;

class ListPayables extends ListRecords
{
    protected static string $resource = PayableResource::class;

    /**
     * Hutang tidak dibuat dari UI: Payable hanya lahir dari
     * confirm penerimaan supplier dan sertifikasi subkon lewat
     * PayableService, sehingga halaman list tanpa aksi header.
     */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
