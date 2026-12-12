<?php

namespace App\Domains\Platform\Support;

use App\Domains\Contract\Models\Project;
use DomainException;

/**
 * Guard read-only proyek Closed untuk service turunan pemilik
 * proyek (fix wave final Tahap 2 Paket D): SATU sumber pemeriksaan
 * `PROJECT_CLOSED` (pola existing ProjectService::update) yang
 * dipakai semua titik masuk mutasi RabRevisionService,
 * ScheduleService, ScheduleCurveService, ContractService,
 * ContractAmendmentService, dan ShopDrawingService — bukan
 * salinan per service. Baca/view tidak berubah; hanya mutasi
 * pada proyek berstatus Closed yang ditolak sebelum tulis
 * (dan, pada jalur bernomor, sebelum nomor dialokasikan).
 */
trait AssertsProjectNotClosed
{
    /**
     * @throws DomainException PROJECT_CLOSED Bila proyek berstatus Closed
     */
    protected function assertProjectNotClosed(Project $project): void
    {
        if ($project->status === Project::STATUS_CLOSED) {
            throw new DomainException('PROJECT_CLOSED');
        }
    }
}
