<?php

namespace App\Domains\FieldHR\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy attendance: baca digerbang fieldhr.attendance.view
 * dengan scope lenient (withinReadScope untuk view), create
 * digerbang .create, dan update digerbang .update dengan
 * scope strict (withinScope) plus proyek bukan Closed
 * (scope strict + proyek tidak Closed + periode ditegakkan
 * ulang AttendanceService saat tulis).
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus:
 * koreksi attendance lewat update service, sehingga ability
 * delete selalu false (pola DailyReportPolicy).
 */
class AttendancePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('fieldhr.attendance.view');
    }

    public function view(User $user, Attendance $attendance): bool
    {
        return $user->can('fieldhr.attendance.view')
            && $this->withinReadScope($user, $attendance);
    }

    public function create(User $user): bool
    {
        return $user->can('fieldhr.attendance.create');
    }

    public function update(User $user, Attendance $attendance): bool
    {
        return $user->can('fieldhr.attendance.update')
            && $this->withinScope($user, $attendance)
            && $attendance->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, Attendance $attendance): bool
    {
        // Selalu false: tidak ada permukaan delete untuk
        // attendance (permission delete tidak di-seed);
        // koreksi status/tanggal lewat update service.
        return false;
    }
}
