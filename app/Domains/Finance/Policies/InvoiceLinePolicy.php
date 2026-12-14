<?php

namespace App\Domains\Finance\Policies;

use App\Domains\Finance\Models\InvoiceLine;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy baris termin mengikuti header (view saja): viewAny/
 * view oleh finance.invoices.view dengan scope lenient
 * (withinReadScope terhadap company/branch turunan header).
 * Baris adalah snapshot yang lahir bersama header lewat
 * InvoiceService — tidak ada jalur create/update/delete
 * tersendiri, sehingga ketiga ability itu selalu false.
 */
class InvoiceLinePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('finance.invoices.view');
    }

    public function view(User $user, InvoiceLine $invoiceLine): bool
    {
        return $user->can('finance.invoices.view')
            && $this->withinReadScope($user, $invoiceLine);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InvoiceLine $invoiceLine): bool
    {
        return false;
    }

    public function delete(User $user, InvoiceLine $invoiceLine): bool
    {
        return false;
    }
}
