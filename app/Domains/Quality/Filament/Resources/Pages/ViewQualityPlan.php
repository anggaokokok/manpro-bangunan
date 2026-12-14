<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Quality\Filament\Resources\QualityPlanResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view rencana mutu: infolist resource saja. Tidak ada
 * transisi status pada rencana (tidak punya kolom status) —
 * perubahan hanya lewat QualityPlanService::update.
 */
class ViewQualityPlan extends ViewRecord
{
    protected static string $resource = QualityPlanResource::class;
}
