<?php

namespace App\Domains\Platform\Approvals\Filament\Resources\Pages;

use App\Domains\Platform\Approvals\Filament\Resources\ApprovalRequestResource;
use Filament\Resources\Pages\ViewRecord;

class ViewApprovalRequest extends ViewRecord
{
    protected static string $resource = ApprovalRequestResource::class;
}
