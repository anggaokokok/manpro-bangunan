<?php

namespace App\Domains\Platform\Periods\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class ProjectPeriodPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('platform.periods.manage');
    }

    public function view(User $user, ProjectPeriod $period): bool
    {
        return $user->can('platform.periods.manage') && $this->withinScope($user, $period);
    }

    public function create(User $user): bool
    {
        return $user->can('platform.periods.manage');
    }

    public function update(User $user, ProjectPeriod $period): bool
    {
        return $user->can('platform.periods.manage') && $this->withinScope($user, $period);
    }

    public function delete(User $user, ProjectPeriod $period): bool
    {
        return $user->can('platform.periods.manage') && $this->withinScope($user, $period);
    }

    /**
     * Aksi penguncian di resource digerbang permission khusus lock
     * (bukan manage) plus scope yang sama; transisi statusnya sendiri
     * hanya lewat PeriodLockService::lock().
     */
    public function lock(User $user, ProjectPeriod $period): bool
    {
        return $user->can('platform.periods.lock') && $this->withinScope($user, $period);
    }
}
