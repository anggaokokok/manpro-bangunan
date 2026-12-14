<?php

namespace App\Domains\Notifications\Filament\Resources\Pages;

use App\Domains\Notifications\Filament\Resources\NotificationLogResource;
use Filament\Resources\Pages\ViewRecord;

class ViewNotificationLog extends ViewRecord
{
    protected static string $resource = NotificationLogResource::class;
}
