<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Procurement\Filament\Resources\StockMovementResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view movement stok: infolist ledger saja. Tidak ada
 * aksi header — ledger append-only tidak punya transisi, edit,
 * atau hapus.
 */
class ViewStockMovement extends ViewRecord
{
    protected static string $resource = StockMovementResource::class;
}
