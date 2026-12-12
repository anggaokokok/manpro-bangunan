<?php

namespace App\Domains\Field\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy pencatatan progres: baca digerbang
 * field.progress-entries.view dengan scope lenient
 * (withinReadScope untuk view), create digerbang .create, dan
 * update digerbang .update dengan scope strict (withinScope)
 * plus proyek bukan Closed (gerbang visibilitas edit Draft dan
 * — Task 3 — attach bukti). Lifecycle Draft tetap hanya lewat
 * ProgressEntryService.
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus:
 * entry salah dicatat dikoreksi lewat updateDraft selagi
 * Draft, sehingga ability delete selalu false (pola
 * DailyReportPolicy).
 */
class ProgressEntryPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('field.progress-entries.view');
    }

    public function view(User $user, ProgressEntry $progressEntry): bool
    {
        return $user->can('field.progress-entries.view')
            && $this->withinReadScope($user, $progressEntry);
    }

    public function create(User $user): bool
    {
        return $user->can('field.progress-entries.create');
    }

    public function update(User $user, ProgressEntry $progressEntry): bool
    {
        return $user->can('field.progress-entries.update')
            && $this->withinScope($user, $progressEntry)
            && $progressEntry->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, ProgressEntry $progressEntry): bool
    {
        // Selalu false: tidak ada permukaan delete untuk
        // pencatatan progres (permission delete tidak di-seed);
        // koreksi lewat updateDraft selagi Draft (pola
        // DailyReportPolicy).
        return false;
    }
}
