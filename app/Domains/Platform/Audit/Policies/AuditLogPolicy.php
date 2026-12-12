<?php

namespace App\Domains\Platform\Audit\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;

class AuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('platform.audit.view');
    }

    public function view(User $user, AuditLog $auditLog): bool
    {
        return $user->can('platform.audit.view')
            && $this->withinScope($user, $auditLog);
    }

    /**
     * Visibilitas mengikuti isolasi company/branch: aktor platform
     * (company_id null) melihat semua baris; aktor terikat hanya baris
     * company-nya dengan branch_id null, branch aktor null, atau branch
     * yang sama. Baris company_id null hanya untuk platform.
     */
    private function withinScope(User $user, AuditLog $auditLog): bool
    {
        if ($user->company_id === null) {
            return true;
        }

        if ($auditLog->company_id === null
            || (int) $auditLog->company_id !== (int) $user->company_id) {
            return false;
        }

        if ($user->branch_id === null || $auditLog->branch_id === null) {
            return true;
        }

        return (int) $user->branch_id === (int) $auditLog->branch_id;
    }
}
