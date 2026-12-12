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
        return $user->can('platform.audit.view');
    }
}
