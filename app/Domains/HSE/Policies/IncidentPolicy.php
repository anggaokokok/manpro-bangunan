<?php

namespace App\Domains\HSE\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Models\Incident;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy insiden K3: baca digerbang hse.incidents.view dengan
 * scope lenient (withinReadScope untuk view), create digerbang
 * .create, dan update digerbang .update dengan scope strict
 * (withinScope) plus proyek bukan Closed (gerbang aksi
 * `completeFollowUp` di resource; tidak ada halaman edit).
 * Penyelesaian tindak lanjut tetap hanya lewat IncidentService.
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus,
 * sehingga ability delete selalu false (pola
 * NonConformancePolicy).
 */
class IncidentPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('hse.incidents.view');
    }

    public function view(User $user, Incident $incident): bool
    {
        return $user->can('hse.incidents.view')
            && $this->withinReadScope($user, $incident);
    }

    public function create(User $user): bool
    {
        return $user->can('hse.incidents.create');
    }

    public function update(User $user, Incident $incident): bool
    {
        return $user->can('hse.incidents.update')
            && $this->withinScope($user, $incident)
            && $incident->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, Incident $incident): bool
    {
        // Selalu false: tidak ada permukaan delete untuk insiden
        // K3 (permission delete tidak di-seed); tindak lanjut
        // lewat aksi `completeFollowUp` yang memanggil
        // IncidentService.
        return false;
    }
}
