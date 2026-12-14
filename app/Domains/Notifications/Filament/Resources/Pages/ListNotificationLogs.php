<?php

namespace App\Domains\Notifications\Filament\Resources\Pages;

use App\Domains\Notifications\Filament\Resources\NotificationLogResource;
use Filament\Resources\Pages\ListRecords;

class ListNotificationLogs extends ListRecords
{
    protected static string $resource = NotificationLogResource::class;
}
