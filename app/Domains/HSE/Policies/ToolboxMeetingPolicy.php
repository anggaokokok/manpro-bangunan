<?php

namespace App\Domains\HSE\Policies;

use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy toolbox meeting: baca digerbang
 * hse.toolbox-meetings.view dengan scope lenient
 * (withinReadScope untuk view), create digerbang
 * hse.toolbox-meetings.create (scope strict terhadap proyek
 * + proyek bukan Closed ditegakkan ToolboxMeetingService
 * saat pembuatan).
 *
 * Tidak ada permission `update` dan tidak ada halaman edit:
 * record fakta selesai saat dibuat, sehingga ability update
 * sengaja tidak didefinisikan (pola ContractAmendmentPolicy).
 * Tidak ada permission delete dan tidak ada permukaan hapus,
 * sehingga ability delete selalu false.
 */
class ToolboxMeetingPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('hse.toolbox-meetings.view');
    }

    public function view(User $user, ToolboxMeeting $toolboxMeeting): bool
    {
        return $user->can('hse.toolbox-meetings.view')
            && $this->withinReadScope($user, $toolboxMeeting);
    }

    public function create(User $user): bool
    {
        return $user->can('hse.toolbox-meetings.create');
    }

    public function delete(User $user, ToolboxMeeting $toolboxMeeting): bool
    {
        // Selalu false: tidak ada permukaan delete untuk
        // toolbox meeting (permission delete tidak di-seed).
        return false;
    }
}
