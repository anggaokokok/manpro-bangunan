<?php

namespace App\Domains\Platform\Audit\Filament\Resources\Pages;

use App\Domains\Platform\Audit\Filament\Resources\AuditLogResource;
use Filament\Resources\Pages\ViewRecord;

class ViewAuditLog extends ViewRecord
{
    protected static string $resource = AuditLogResource::class;
}
