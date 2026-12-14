<?php

namespace App\Domains\Quality\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Quality\Models\NonConformance;

/**
 * Policy NCR: baca digerbang quality.non-conformances.view dengan
 * scope lenient (withinReadScope untuk view), create digerbang
 * .create, dan update digerbang .update dengan scope strict
 * (withinScope) plus proyek bukan Closed (gerbang aksi `close` di
 * resource; tidak ada halaman edit). Lifecycle Open -> Closed tetap
 * hanya lewat NonConformanceService — status tidak diubah langsung.
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus, sehingga
 * ability delete selalu false (pola QualityInspectionPolicy).
 */
class NonConformancePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('quality.non-conformances.view');
    }

    public function view(User $user, NonConformance $nonConformance): bool
    {
        return $user->can('quality.non-conformances.view')
            && $this->withinReadScope($user, $nonConformance);
    }

    public function create(User $user): bool
    {
        return $user->can('quality.non-conformances.create');
    }

    public function update(User $user, NonConformance $nonConformance): bool
    {
        return $user->can('quality.non-conformances.update')
            && $this->withinScope($user, $nonConformance)
            && $nonConformance->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, NonConformance $nonConformance): bool
    {
        // Selalu false: tidak ada permukaan delete untuk NCR
        // (permission delete tidak di-seed); penutupan lewat aksi
        // `close` yang memanggil NonConformanceService.
        return false;
    }
}
