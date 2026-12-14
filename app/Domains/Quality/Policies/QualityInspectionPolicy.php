<?php

namespace App\Domains\Quality\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Quality\Models\QualityInspection;

/**
 * Policy inspeksi mutu: baca digerbang quality.inspections.view
 * dengan scope lenient (withinReadScope untuk view), create
 * digerbang .create, dan update digerbang .update dengan scope
 * strict (withinScope) plus proyek bukan Closed (gerbang edit
 * Draft, field berkas BA/bukti, dan aksi record result).
 * Lifecycle tetap hanya lewat QualityInspectionService.
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus:
 * koreksi Draft lewat updateDraft, sehingga ability delete
 * selalu false (pola DailyReportPolicy).
 */
class QualityInspectionPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('quality.inspections.view');
    }

    public function view(User $user, QualityInspection $qualityInspection): bool
    {
        return $user->can('quality.inspections.view')
            && $this->withinReadScope($user, $qualityInspection);
    }

    public function create(User $user): bool
    {
        return $user->can('quality.inspections.create');
    }

    public function update(User $user, QualityInspection $qualityInspection): bool
    {
        return $user->can('quality.inspections.update')
            && $this->withinScope($user, $qualityInspection)
            && $qualityInspection->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, QualityInspection $qualityInspection): bool
    {
        // Selalu false: tidak ada permukaan delete untuk inspeksi
        // mutu (permission delete tidak di-seed); koreksi Draft
        // lewat updateDraft (pola DailyReportPolicy).
        return false;
    }
}
