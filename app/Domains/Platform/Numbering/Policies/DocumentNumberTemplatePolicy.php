<?php

namespace App\Domains\Platform\Numbering\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Models\DocumentNumberTemplate;

class DocumentNumberTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('platform.numbering.manage');
    }

    public function view(User $user, DocumentNumberTemplate $template): bool
    {
        return $user->can('platform.numbering.manage') && $this->withinScope($user, $template);
    }

    public function create(User $user): bool
    {
        return $user->can('platform.numbering.manage');
    }

    public function update(User $user, DocumentNumberTemplate $template): bool
    {
        return $user->can('platform.numbering.manage') && $this->withinScope($user, $template);
    }

    public function delete(User $user, DocumentNumberTemplate $template): bool
    {
        return $user->can('platform.numbering.manage') && $this->withinScope($user, $template);
    }

    /**
     * Visibilitas mengikuti isolasi company/branch yang sama dengan
     * AuditLogPolicy: aktor platform (company_id null) melihat semua
     * baris termasuk template global; aktor terikat hanya baris
     * company-nya dengan branch_id null, branch aktor null, atau branch
     * yang sama. Baris company_id null (global) hanya untuk platform.
     */
    private function withinScope(User $user, DocumentNumberTemplate $template): bool
    {
        if ($user->company_id === null) {
            return true;
        }

        if ($template->company_id === null
            || (int) $template->company_id !== (int) $user->company_id) {
            return false;
        }

        if ($user->branch_id === null || $template->branch_id === null) {
            return true;
        }

        return (int) $user->branch_id === (int) $template->branch_id;
    }
}
