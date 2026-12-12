<?php

namespace App\Domains\Platform\Approvals\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Gerbang Filament untuk inbox persetujuan: permission
 * approvals.requests.submit/approve + withinScope
 * company/branch + bukan pembuat untuk approve/reject — cermin
 * aturan ApprovalService di lapisan UI (service tetap memeriksa
 * ulang urutan lengkapnya, termasuk peran snapshot step dan
 * delegasi, untuk setiap pemanggil).
 *
 * submit(User, subjectKey) bukan ability resource Laravel biasa:
 * aksi Filament pada resource subjek memanggil method ini secara
 * eksplisit dengan subject_key yang sama persis (ruling P-22),
 * bukan mengandalkan konvensi Gate.
 */
class ApprovalRequestPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('approvals.requests.submit')
            || $user->can('approvals.requests.approve');
    }

    public function view(User $user, ApprovalRequest $request): bool
    {
        return $this->viewAny($user) && $this->withinScope($user, $request);
    }

    /**
     * Boleh mengajukan persetujuan untuk subject_key ini; resource
     * subjek juga menggabungkannya dengan gerbang subjeknya sendiri
     * (mis. update lampiran).
     */
    public function submit(User $user, string $subjectKey): bool
    {
        return $subjectKey !== '' && $user->can('approvals.requests.submit');
    }

    public function approve(User $user, ApprovalRequest $request): bool
    {
        return $user->can('approvals.requests.approve')
            && $this->withinScope($user, $request)
            && (int) $request->submitted_by !== (int) $user->getAuthIdentifier();
    }

    public function reject(User $user, ApprovalRequest $request): bool
    {
        return $user->can('approvals.requests.approve')
            && $this->withinScope($user, $request)
            && (int) $request->submitted_by !== (int) $user->getAuthIdentifier();
    }
}
