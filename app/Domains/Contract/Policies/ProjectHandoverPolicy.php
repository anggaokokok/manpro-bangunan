<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Gerbang baca catatan serah terima: permission proyek
 * `contract.projects.view` + baca lenient withinReadScope terhadap
 * record (company/branch dari proyek pemiliknya, platform tanpa
 * filter). Tidak ada ability tulis di sini — pencatatan PHO/FHO dan
 * as-built hanya lewat ProjectHandoverService dari aksi resource
 * proyek yang digerbang ProjectPolicy; ProjectHandover tidak
 * menjadi resource Filament mandiri (keputusan plan Task 7).
 */
class ProjectHandoverPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.projects.view');
    }

    public function view(User $user, ProjectHandover $projectHandover): bool
    {
        return $this->viewAny($user) && $this->withinReadScope($user, $projectHandover);
    }
}
