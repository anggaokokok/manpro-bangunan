<?php

namespace App\Domains\Platform\Periods\Policies;

use App\Domains\Contract\Models\Project;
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

    /**
     * Periode Closed immutable lewat UI: hanya periode Open milik
     * proyek yang belum Closed yang boleh diubah/dihapus (fix review
     * Task 6 + perluasan C-07: proyek pemilik Closed read-only).
     * Tanpanya aktor manage tanpa
     * lock dapat menghapus baris Closed lalu membuat ulang Open pada
     * slot unique yang sama — bypass penguncian. Satu-satunya transisi
     * yang tersisa untuk baris Closed tidak ada; untuk Open, penutupan
     * tetap lewat aksi lock/PeriodLockService.
     */
    public function update(User $user, ProjectPeriod $period): bool
    {
        return $user->can('platform.periods.manage')
            && $this->withinScope($user, $period)
            && $period->project?->status !== Project::STATUS_CLOSED
            && $period->status === ProjectPeriod::STATUS_OPEN;
    }

    public function delete(User $user, ProjectPeriod $period): bool
    {
        return $user->can('platform.periods.manage')
            && $this->withinScope($user, $period)
            && $period->project?->status !== Project::STATUS_CLOSED
            && $period->status === ProjectPeriod::STATUS_OPEN;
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
