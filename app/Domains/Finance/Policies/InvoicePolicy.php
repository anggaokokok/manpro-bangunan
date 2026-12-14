<?php

namespace App\Domains\Finance\Policies;

use App\Domains\Contract\Models\Project;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy header termin: viewAny/view oleh finance.invoices.view
 * dengan scope lenient (withinReadScope), create oleh .create,
 * update oleh .update dengan scope strict (withinScope) plus
 * proyek bukan Closed. `submit` adalah gerbang aksi UI pengajuan
 * (permission approvals.requests.submit existing + strict +
 * bukan Closed) — penegakan sesungguhnya ada di service +
 * ApprovalService (Task 3). Tidak ada permission delete: tidak
 * ada aksi hapus generik termin (arsip dokumen memakai
 * cancelDraft untuk draft), sehingga ability delete selalu
 * false.
 */
class InvoicePolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('finance.invoices.view');
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $user->can('finance.invoices.view')
            && $this->withinReadScope($user, $invoice);
    }

    public function create(User $user): bool
    {
        return $user->can('finance.invoices.create');
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $user->can('finance.invoices.update')
            && $this->withinScope($user, $invoice)
            && $invoice->project?->status !== Project::STATUS_CLOSED;
    }

    /**
     * Gerbang UI aksi submit termin (bukan keputusan approval):
     * permission pengajuan approval existing + scope strict +
     * proyek bukan Closed. Visibilitas status Draft/Rejected
     * ditambahkan resource; service memeriksa ulang semuanya.
     */
    public function submit(User $user, Invoice $invoice): bool
    {
        return $user->can('approvals.requests.submit')
            && $this->withinScope($user, $invoice)
            && $invoice->project?->status !== Project::STATUS_CLOSED;
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        // Selalu false: tidak ada permukaan delete untuk termin
        // (permission delete tidak di-seed) — ability ini
        // dipertahankan eksplisit-false agar penolakan deterministik
        // (pola MaterialApprovalPolicy).
        return false;
    }
}
