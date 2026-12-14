<?php

namespace App\Domains\Quality\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Quality\Models\LabTest;

/**
 * Policy uji lab: baca digerbang quality.lab-tests.view dengan
 * scope lenient (withinReadScope untuk view), create digerbang
 * .create, dan update digerbang .update dengan scope strict
 * (withinScope) plus proyek bukan Closed (gerbang edit Draft, field
 * berkas hasil lab, dan aksi catat hasil). Lifecycle tetap hanya
 * lewat LabTestService.
 *
 * Tidak ada permission delete dan tidak ada permukaan hapus:
 * koreksi Draft lewat updateDraft, sehingga ability delete selalu
 * false (pola QualityInspectionPolicy/DailyReportPolicy).
 */
class LabTestPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('quality.lab-tests.view');
    }

    public function view(User $user, LabTest $labTest): bool
    {
        return $user->can('quality.lab-tests.view')
            && $this->withinReadScope($user, $labTest);
    }

    public function create(User $user): bool
    {
        return $user->can('quality.lab-tests.create');
    }

    public function update(User $user, LabTest $labTest): bool
    {
        return $user->can('quality.lab-tests.update')
            && $this->withinScope($user, $labTest)
            && $labTest->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, LabTest $labTest): bool
    {
        // Selalu false: tidak ada permukaan delete untuk uji lab
        // (permission delete tidak di-seed); koreksi Draft lewat
        // updateDraft (pola QualityInspectionPolicy).
        return false;
    }
}
