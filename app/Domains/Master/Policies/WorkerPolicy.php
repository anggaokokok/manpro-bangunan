<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Worker;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class WorkerPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.workers.view');
    }

    public function view(User $user, Worker $worker): bool
    {
        return $user->can('master.workers.view') && $this->withinScope($user, $worker);
    }

    public function create(User $user): bool
    {
        return $user->can('master.workers.create');
    }

    public function update(User $user, Worker $worker): bool
    {
        return $user->can('master.workers.update') && $this->withinScope($user, $worker);
    }

    public function delete(User $user, Worker $worker): bool
    {
        return $user->can('master.workers.delete') && $this->withinScope($user, $worker);
    }
}
