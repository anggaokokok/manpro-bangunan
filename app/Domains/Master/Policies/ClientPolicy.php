<?php

namespace App\Domains\Master\Policies;

use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

class ClientPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('master.clients.view');
    }

    public function view(User $user, Client $client): bool
    {
        return $user->can('master.clients.view') && $this->withinScope($user, $client);
    }

    public function create(User $user): bool
    {
        return $user->can('master.clients.create');
    }

    public function update(User $user, Client $client): bool
    {
        return $user->can('master.clients.update') && $this->withinScope($user, $client);
    }

    public function delete(User $user, Client $client): bool
    {
        return $user->can('master.clients.delete') && $this->withinScope($user, $client);
    }
}
