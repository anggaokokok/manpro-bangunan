<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Procurement\Filament\Resources\PayableResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view hutang: infolist proyeksi baca saja. Tidak ada
 * aksi header — hutang tidak diubah/dilunasi dari UI pada
 * tahap ini (pembayaran adalah Tahap 7).
 */
class ViewPayable extends ViewRecord
{
    protected static string $resource = PayableResource::class;
}
