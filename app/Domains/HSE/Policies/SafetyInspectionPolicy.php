<?php

namespace App\Domains\HSE\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Models\SafetyInspection;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy inspeksi K3: baca digerbang hse.safety-inspections.view
 * dengan scope lenient (withinReadScope untuk view), create
 * digerbang .create, dan update digerbang .update dengan scope
 * strict (withinScope) plus proyek bukan Closed (gerbang aksi
 * `completeFollowUp` di resource; tidak ada halaman edit).
 * Penyelesaian tindak lanjut tetap hanya lewat
 * SafetyInspectionService.
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus,
 * sehingga ability delete selalu false (pola
 * NonConformancePolicy).
 */
class SafetyInspectionPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('hse.safety-inspections.view');
    }

    public function view(User $user, SafetyInspection $safetyInspection): bool
    {
        return $user->can('hse.safety-inspections.view')
            && $this->withinReadScope($user, $safetyInspection);
    }

    public function create(User $user): bool
    {
        return $user->can('hse.safety-inspections.create');
    }

    public function update(User $user, SafetyInspection $safetyInspection): bool
    {
        return $user->can('hse.safety-inspections.update')
            && $this->withinScope($user, $safetyInspection)
            && $safetyInspection->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, SafetyInspection $safetyInspection): bool
    {
        // Selalu false: tidak ada permukaan delete untuk inspeksi
        // K3 (permission delete tidak di-seed); tindak lanjut
        // lewat aksi `completeFollowUp` yang memanggil
        // SafetyInspectionService.
        return false;
    }
}
