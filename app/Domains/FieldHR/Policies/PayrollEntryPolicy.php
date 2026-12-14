<?php

namespace App\Domains\FieldHR\Policies;

use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy payroll: baca digerbang fieldhr.payroll-entries.view
 * dengan scope lenient (withinReadScope untuk view), create
 * digerbang .create (scope strict terhadap proyek + proyek
 * bukan Closed ditegakkan PayrollEntryService saat pembuatan).
 *
 * Tidak ada permission `update` dan tidak ada halaman edit:
 * payroll adalah record kewajiban terposting — koreksi lewat
 * entri baru — sehingga ability update sengaja tidak
 * didefinisikan (pola ToolboxMeetingPolicy). Tidak ada
 * permission delete dan tidak ada permukaan hapus, sehingga
 * ability delete selalu false.
 */
class PayrollEntryPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('fieldhr.payroll-entries.view');
    }

    public function view(User $user, PayrollEntry $payrollEntry): bool
    {
        return $user->can('fieldhr.payroll-entries.view')
            && $this->withinReadScope($user, $payrollEntry);
    }

    public function create(User $user): bool
    {
        return $user->can('fieldhr.payroll-entries.create');
    }

    public function delete(User $user, PayrollEntry $payrollEntry): bool
    {
        // Selalu false: tidak ada permukaan delete untuk
        // payroll (permission delete tidak di-seed).
        return false;
    }
}
