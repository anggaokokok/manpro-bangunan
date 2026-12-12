<?php

namespace App\Domains\Platform\Audit\Filament\Resources\Pages;

use App\Domains\Platform\Audit\Filament\Resources\AuditLogResource;
use Filament\Resources\Pages\ListRecords;

class ListAuditLogs extends ListRecords
{
    protected static string $resource = AuditLogResource::class;
}
