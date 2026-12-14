<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Quality\Filament\Resources\QualityInspectionResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view inspeksi mutu: infolist resource saja, termasuk
 * daftar berita acara & bukti attachments() per tipe beserta
 * statusnya. Tidak ada aksi transisi di halaman ini — lifecycle
 * inspeksi hanya bergerak lewat service dan aksi tabel
 * recordResult resource.
 */
class ViewQualityInspection extends ViewRecord
{
    protected static string $resource = QualityInspectionResource::class;
}
