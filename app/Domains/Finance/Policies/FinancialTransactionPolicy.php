<?php

namespace App\Domains\Finance\Policies;

use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ledger kas: viewAny/view oleh
 * finance.financial-transactions.view dengan scope lenient
 * (withinReadScope untuk view), create oleh .create (scope
 * strict terhadap proyek + proyek bukan Closed + gerbang
 * periode ditegakkan FinancialTransactionService saat
 * pembuatan). Ledger append-only: update selalu false dan
 * tidak ada method delete — tidak ada permukaan edit/hapus
 * sama sekali (koreksi lewat baris kas baru pada domain
 * pemiliknya).
 */
class FinancialTransactionPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('finance.financial-transactions.view');
    }

    public function view(User $user, FinancialTransaction $financialTransaction): bool
    {
        return $user->can('finance.financial-transactions.view')
            && $this->withinReadScope($user, $financialTransaction);
    }

    public function create(User $user): bool
    {
        return $user->can('finance.financial-transactions.create');
    }

    public function update(User $user, FinancialTransaction $financialTransaction): bool
    {
        // Selalu false: ledger append-only tidak punya jalur ubah.
        return false;
    }
}
