<?php

namespace App\Domains\Quality\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Quality\Models\QualityPlan;

/**
 * Policy rencana mutu: baca digerbang quality.quality-plans.view
 * dengan scope lenient (withinReadScope untuk view), create
 * digerbang .create, dan update digerbang .update dengan scope
 * strict (withinScope) plus proyek bukan Closed. Lifecycle
 * tetap hanya lewat QualityPlanService.
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus:
 * koreksi rencana lewat update, sehingga ability delete selalu
 * false (pola DailyReportPolicy).
 */
class QualityPlanPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('quality.quality-plans.view');
    }

    public function view(User $user, QualityPlan $qualityPlan): bool
    {
        return $user->can('quality.quality-plans.view')
            && $this->withinReadScope($user, $qualityPlan);
    }

    public function create(User $user): bool
    {
        return $user->can('quality.quality-plans.create');
    }

    public function update(User $user, QualityPlan $qualityPlan): bool
    {
        return $user->can('quality.quality-plans.update')
            && $this->withinScope($user, $qualityPlan)
            && $qualityPlan->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, QualityPlan $qualityPlan): bool
    {
        // Selalu false: tidak ada permukaan delete untuk rencana
        // mutu (permission delete tidak di-seed); koreksi lewat
        // QualityPlanService::update (pola DailyReportPolicy).
        return false;
    }
}
