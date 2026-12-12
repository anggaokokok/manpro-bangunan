<?php

namespace App\Domains\Platform\Approvals\Filament\Resources\Pages;

use App\Domains\Platform\Approvals\Filament\Resources\ApprovalRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListApprovalRequests extends ListRecords
{
    protected static string $resource = ApprovalRequestResource::class;
}
