<?php

namespace App\Domains\Field\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy header laporan harian: baca digerbang
 * field.daily-reports.view dengan scope lenient
 * (withinReadScope untuk view), create digerbang .create, dan
 * update digerbang .update dengan scope strict (withinScope)
 * plus proyek bukan Closed. Digunakan juga sebagai gerbang
 * visibilitas aksi submit (lifecycle tetap hanya lewat
 * DailyReportService). Tidak ada permission delete dan tidak
 * ada permukaan hapus: laporan salah tanggal dikoreksi lewat
 * updateDraft selagi Draft, sehingga ability delete selalu
 * false (pola amendment/MRQ).
 */
class DailyReportPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('field.daily-reports.view');
    }

    public function view(User $user, DailyReport $dailyReport): bool
    {
        return $user->can('field.daily-reports.view')
            && $this->withinReadScope($user, $dailyReport);
    }

    public function create(User $user): bool
    {
        return $user->can('field.daily-reports.create');
    }

    public function update(User $user, DailyReport $dailyReport): bool
    {
        return $user->can('field.daily-reports.update')
            && $this->withinScope($user, $dailyReport)
            && $dailyReport->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, DailyReport $dailyReport): bool
    {
        // Selalu false: tidak ada permukaan delete untuk laporan
        // harian (permission delete tidak di-seed); koreksi
        // tanggal lewat updateDraft selagi Draft (pola
        // ContractAmendmentPolicy).
        return false;
    }
}
