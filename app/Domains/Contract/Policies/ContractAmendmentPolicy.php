<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ContractAmendment mengikuti pola Contract: baca
 * digerbang contract.amendments.view dengan scope lenient
 * (withinReadScope) terhadap kontrak induknya; create digerbang
 * contract.amendments.create (scope strict terhadap kontrak
 * ditegakkan ContractAmendmentService saat pembuatan). Delete
 * selalu false (fix wave final): amendment tidak punya permukaan
 * hapus — menghapus amendment Draft/Rejected akan meninggalkan
 * revisi salinannya yatim; permission
 * contract.amendments.delete dicabut dari katalog dan tidak ada
 * DeleteAction di resource, sehingga tidak ada permission yatim.
 *
 * Tidak ada permission/ability `update`: resource Task 12 memang
 * tidak menyediakan form edit amendment (isi VO diubah lewat item
 * revisi salinan di RabItemResource), sehingga permission update
 * tidak di-seed sebagai katalog yatim (preflight C-12). Aksi
 * submit_approval di resource digerbang scope strict + gerbang
 * pengajuan approval `rab_revision` pada ApprovalRequestPolicy,
 * dan service memeriksa ulang scope strict.
 */
class ContractAmendmentPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.amendments.view');
    }

    public function view(User $user, ContractAmendment $amendment): bool
    {
        $contract = $amendment->contract;

        return $contract !== null
            && $user->can('contract.amendments.view')
            && $this->withinReadScope($user, $contract);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.amendments.create');
    }

    public function delete(User $user, ContractAmendment $amendment): bool
    {
        // Selalu false: tidak ada permukaan delete untuk amendment
        // (lihat docblock kelas) — ability ini dipertahankan
        // eksplisit-false agar penolakan deterministik dan tidak
        // bergantung pada absence method di Gate.
        return false;
    }
}
