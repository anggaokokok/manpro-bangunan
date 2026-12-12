<?php

namespace App\Domains\Platform\Policies\Concerns;

use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

trait ChecksCompanyBranch
{
    public function withinScope(User $user, Model $model): bool
    {
        if ($user->company_id === null) {
            return true;
        }

        // Model tanpa kolom company_id (mis. Role global) tidak memiliki
        // scope untuk diverifikasi; gerbang permission di policy tetap berlaku.
        if (! Schema::hasColumn($model->getTable(), 'company_id')) {
            return true;
        }

        if ((int) $user->company_id !== (int) $model->getAttribute('company_id')) {
            return false;
        }

        if ($user->branch_id === null) {
            return true;
        }

        if ($model->getAttribute('branch_id') === null && ! Schema::hasColumn($model->getTable(), 'branch_id')) {
            return false;
        }

        return (int) $user->branch_id === (int) $model->getAttribute('branch_id');
    }
}
