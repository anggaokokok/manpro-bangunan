<?php

namespace App\Domains\Platform\Policies\Concerns;

use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Model;

trait ChecksCompanyBranch
{
    public function withinScope(User $user, Model $model): bool
    {
        if ($user->company_id === null) {
            return true;
        }

        if ((int) $user->company_id !== (int) $model->getAttribute('company_id')) {
            return false;
        }

        if ($user->branch_id === null) {
            return true;
        }

        return (int) $user->branch_id === (int) $model->getAttribute('branch_id');
    }
}
