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
            'master.clients.view',
            'master.clients.create',
            'master.clients.update',
            'master.clients.delete',
            'master.suppliers.view',
            'master.suppliers.create',
            'master.suppliers.update',
            'master.suppliers.delete',
            'master.subcontractors.view',
            'master.subcontractors.create',
            'master.subcontractors.update',
            'master.subcontractors.delete',
            'master.workers.view',
            'master.workers.create',
            'master.workers.update',
            'master.workers.delete',
            'master.equipment.view',
            'master.equipment.create',
            'master.equipment.update',
            'master.equipment.delete',
        ];
    }
}
