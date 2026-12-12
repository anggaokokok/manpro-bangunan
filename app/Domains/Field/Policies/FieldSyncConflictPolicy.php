<?php

namespace App\Domains\Field\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy antrean konflik sinkron: viewAny/view oleh
 * field.sync-conflicts.view (+ withinReadScope lenient),
 * update oleh .update + scope strict (withinScope) + proyek
 * (bila terisi) bukan Closed — gerbang aksi resolve di
 * resource. Penegakan resolve sesungguhnya ada di
 * FieldSyncService::resolveConflict (wajib Open + strict);
 * policy tidak pernah membuat baris konflik (create selalu
 * false: baris hanya lahir dari kegagalan sinkron), dan tidak
 * ada permukaan hapus (delete selalu false, pola
 * DailyReportPolicy/OpnamePeriodPolicy).
 */
class FieldSyncConflictPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('field.sync-conflicts.view');
    }

    public function view(User $user, FieldSyncConflict $fieldSyncConflict): bool
    {
        return $user->can('field.sync-conflicts.view')
            && $this->withinReadScope($user, $fieldSyncConflict);
    }

    public function create(User $user): bool
    {
        // Selalu false: tidak ada permukaan create konflik —
        // baris hanya dibuat FieldSyncService::syncBatch.
        return false;
    }

    public function update(User $user, FieldSyncConflict $fieldSyncConflict): bool
    {
        return $user->can('field.sync-conflicts.update')
            && $this->withinScope($user, $fieldSyncConflict)
            && $fieldSyncConflict->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, FieldSyncConflict $fieldSyncConflict): bool
    {
        // Selalu false: tidak ada permukaan delete untuk
        // antrean konflik (permission delete tidak di-seed);
        // konflik selesai lewat resolve.
        return false;
    }
}
