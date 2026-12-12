<?php

namespace App\Domains\Field\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy kelompok opname: baca digerbang
 * field.opname-periods.view dengan scope lenient
 * (withinReadScope untuk view), create digerbang .create, dan
 * update digerbang .update dengan scope strict (withinScope)
 * plus proyek bukan Closed. Digunakan juga sebagai gerbang
 * visibilitas aksi tambah/kurangi entry (lifecycle tetap hanya
 * lewat OpnamePeriodService). `submit` adalah gerbang aksi UI
 * pengajuan (permission approvals.requests.submit existing +
 * strict + bukan Closed); penegakan sesungguhnya ada di
 * OpnamePeriodService + ApprovalService. Tidak ada permission
 * delete dan tidak ada permukaan hapus: kelompok salah periode
 * dikoreksi lewat jalur service, sehingga ability delete selalu
 * false (pola DailyReportPolicy/MaterialApprovalPolicy).
 */
class OpnamePeriodPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('field.opname-periods.view');
    }

    public function view(User $user, OpnamePeriod $opnamePeriod): bool
    {
        return $user->can('field.opname-periods.view')
            && $this->withinReadScope($user, $opnamePeriod);
    }

    public function create(User $user): bool
    {
        return $user->can('field.opname-periods.create');
    }

    public function update(User $user, OpnamePeriod $opnamePeriod): bool
    {
        return $user->can('field.opname-periods.update')
            && $this->withinScope($user, $opnamePeriod)
            && $opnamePeriod->project?->status !== Project::STATUS_CLOSED;
    }

    /**
     * Gerbang UI aksi submit_approval (bukan keputusan approval):
     * permission pengajuan approval existing + scope strict +
     * proyek bukan Closed. Visibilitas status Draft/Rejected
     * ditambahkan resource; service memeriksa ulang semuanya.
     */
    public function submit(User $user, OpnamePeriod $opnamePeriod): bool
    {
        return $user->can('approvals.requests.submit')
            && $this->withinScope($user, $opnamePeriod)
            && $opnamePeriod->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, OpnamePeriod $opnamePeriod): bool
    {
        // Selalu false: tidak ada permukaan delete untuk
        // kelompok opname (permission delete tidak di-seed);
        // koreksi lewat jalur service (pola
        // DailyReportPolicy).
        return false;
    }
}
