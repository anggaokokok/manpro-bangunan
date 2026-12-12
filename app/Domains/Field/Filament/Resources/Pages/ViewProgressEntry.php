<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\ProgressEntryResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view pencatatan progres: infolist resource saja,
 * termasuk daftar bukti progres attachments() per tipe beserta
 * statusnya. Tidak ada aksi transisi di halaman ini — lifecycle
 * entry hanya bergerak lewat service Task 2/3/4/5.
 */
class ViewProgressEntry extends ViewRecord
{
    protected static string $resource = ProgressEntryResource::class;
}
