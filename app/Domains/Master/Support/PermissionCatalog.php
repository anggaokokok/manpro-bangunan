<?php

namespace App\Domains\Master\Support;

class PermissionCatalog
{
    /**
     * Daftar string permission kanonis tahap ini.
     *
     * Task berikutnya menambah permission domainnya sendiri dengan pola
     * `<domain>.<resource>.<action>`.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            'platform.companies.manage',
            'platform.branches.manage',
            'platform.users.manage',
            'platform.roles.manage',
            'platform.audit.view',
            'platform.periods.manage',
            'platform.periods.lock',
            'platform.numbering.manage',
            'approvals.requests.submit',
            'approvals.requests.approve',
            'approvals.config.manage',
            'documents.attachments.manage',
            'documents.attachments.approve',
        ];
    }
}
