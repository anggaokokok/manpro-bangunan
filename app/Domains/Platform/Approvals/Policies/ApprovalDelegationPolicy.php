<?php

namespace App\Domains\Platform\Approvals\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;

/**
 * Gerbang delegasi (fix round 1/5, ruling ledger Task 8): delegasi
 * adalah objek administratif level-company (tabelnya tidak
 * memiliki branch_id), sehingga hanya aktor non-branch-bound —
 * platform (company_id null) atau company-bound dengan
 * branch_id null — yang boleh membuat/melihat/mengubah/menghapus
 * delegasi, dan hanya untuk company-nya. Aktor branch-bound
 * ditolak policy untuk semua aksi record-level dan create
 * (fail-closed; eskalasi pengelolaan ke level company/platform).
 * Daftar di resource mengikuti keputusan yang sama: branch-bound
 * selalu kosong tanpa menyentuh kolom branch_id yang tidak ada.
 *
 * Permission approvals.config.manage dipakai karena katalog
 * Task 3 tidak memiliki permission delegasi khusus; delegasi
 * adalah bagian dari konfigurasi approval. Jalur keputusan
 * (ApprovalService) tidak terpengaruh policy ini: scope dan
 * maker-vs-actor tetap diperiksa di service untuk setiap aktor,
 * termasuk delegate branch-bound yang sah.
 */
class ApprovalDelegationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('approvals.config.manage');
    }

    public function view(User $user, ApprovalDelegation $delegation): bool
    {
        return $this->canManageCompanyLevel($user) && $this->withinCompany($user, $delegation);
    }

    public function create(User $user): bool
    {
        return $this->canManageCompanyLevel($user);
    }

    public function update(User $user, ApprovalDelegation $delegation): bool
    {
        return $this->canManageCompanyLevel($user) && $this->withinCompany($user, $delegation);
    }

    public function delete(User $user, ApprovalDelegation $delegation): bool
    {
        return $this->canManageCompanyLevel($user) && $this->withinCompany($user, $delegation);
    }

    /**
     * Non-branch-bound: platform (company_id null) atau aktor
     * level-company (branch_id null), dengan permission manage.
     */
    private function canManageCompanyLevel(User $user): bool
    {
        return $user->can('approvals.config.manage')
            && ($user->company_id === null || $user->branch_id === null);
    }

    /**
     * Delegasi tidak memiliki branch: scope-nya murni company.
     * Aktor platform melihat semua company.
     */
    private function withinCompany(User $user, ApprovalDelegation $delegation): bool
    {
        return $user->company_id === null
            || (int) $delegation->company_id === (int) $user->company_id;
    }
}
