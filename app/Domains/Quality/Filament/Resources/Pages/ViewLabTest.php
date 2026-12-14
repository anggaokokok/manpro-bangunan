<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Quality\Filament\Resources\LabTestResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view uji lab: infolist resource saja, termasuk daftar
 * bukti `lab_result` attachments() beserta statusnya. Tidak ada
 * aksi transisi di halaman ini — lifecycle uji lab hanya bergerak
 * lewat service dan aksi tabel recordResult resource.
 */
class ViewLabTest extends ViewRecord
{
    protected static string $resource = LabTestResource::class;
}
