<?php

namespace App\Domains\Contract\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy Project: baca digerbang contract.projects.view dengan scope
 * lenient (withinReadScope — baris branch-null terlihat se-company),
 * mutasi digerbang permission-nya masing-masing dengan scope strict
 * (withinScope). Proyek Closed tidak dapat diubah/dihapus lewat
 * update/delete (surface generik; service tetap backstop).
 */
class ProjectPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('contract.projects.view');
    }

    public function view(User $user, Project $project): bool
    {
        return $user->can('contract.projects.view') && $this->withinReadScope($user, $project);
    }

    public function create(User $user): bool
    {
        return $user->can('contract.projects.create');
    }

    public function update(User $user, Project $project): bool
    {
        return $user->can('contract.projects.update')
            && $this->withinScope($user, $project)
            && $project->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, Project $project): bool
    {
        return $user->can('contract.projects.delete')
            && $this->withinScope($user, $project)
            && $project->status !== Project::STATUS_CLOSED;
    }

    public function close(User $user, Project $project): bool
    {
        return $user->can('contract.projects.close') && $this->withinScope($user, $project);
    }
}
