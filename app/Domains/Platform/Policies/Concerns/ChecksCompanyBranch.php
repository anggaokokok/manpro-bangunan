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

    /**
     * Predikat baca lenient untuk entitas baru Tahap 2 (semantik
     * branch-null final Tahap 1): aktor platform lolos tanpa filter
     * company, company wajib sama untuk aktor terikat, aktor
     * branch-null lolos, dan record branch-null (level company)
     * terlihat oleh aktor terikat cabang se-company. Berbeda dari
     * withinScope() strict di atas — yang tidak berubah perilakunya
     * — yang menolak record branch-null bagi aktor terikat cabang.
     */
    public function withinReadScope(User $user, Model $model): bool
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

        $recordBranchId = $model->getAttribute('branch_id');

        if ($recordBranchId === null) {
            return true;
        }

        return (int) $user->branch_id === (int) $recordBranchId;
    }
}
