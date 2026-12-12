<?php

namespace App\Domains\Procurement\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\MaterialApproval;

/**
 * Policy submittal material: baca digerbang
 * procurement.material-approvals.view dengan scope lenient
 * (withinReadScope), create digerbang .create, dan update
 * digerbang .update dengan scope strict (withinScope) plus
 * proyek bukan Closed. `submit` adalah gerbang aksi UI pengajuan
 * (permission approvals.requests.submit existing + strict +
 * bukan Closed); penegakan sesungguhnya ada di
 * MaterialApprovalService + ApprovalService. Tidak ada permission
 * delete: tidak ada permukaan hapus submittal, sehingga ability
 * delete selalu false.
 */
class MaterialApprovalPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('procurement.material-approvals.view');
    }

    public function view(User $user, MaterialApproval $materialApproval): bool
    {
        return $user->can('procurement.material-approvals.view')
            && $this->withinReadScope($user, $materialApproval);
    }

    public function create(User $user): bool
    {
        return $user->can('procurement.material-approvals.create');
    }

    public function update(User $user, MaterialApproval $materialApproval): bool
    {
        return $user->can('procurement.material-approvals.update')
            && $this->withinScope($user, $materialApproval)
            && $materialApproval->project?->status !== Project::STATUS_CLOSED;
    }

    /**
     * Gerbang UI aksi submit_approval (bukan keputusan approval):
     * permission pengajuan approval existing + scope strict +
     * proyek bukan Closed. Visibilitas status Draft/Rejected
     * ditambahkan resource; service memeriksa ulang semuanya.
     */
    public function submit(User $user, MaterialApproval $materialApproval): bool
    {
        return $user->can('approvals.requests.submit')
            && $this->withinScope($user, $materialApproval)
            && $materialApproval->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, MaterialApproval $materialApproval): bool
    {
        // Selalu false: tidak ada permukaan delete untuk submittal
        // material (permission delete tidak di-seed) — ability ini
        // dipertahankan eksplisit-false agar penolakan deterministik
        // (pola PurchaseRequestPolicy).
        return false;
    }
}
