<?php

namespace App\Domains\Platform\Support;

use App\Domains\Master\Models\User;
use Closure;

class CompanyContext
{
    private ?int $companyId = null;

    private ?int $branchId = null;

    private ?int $userId = null;

    /**
     * User konteks saat ini, bila id user konteks diketahui.
     *
     * Lookup berdasarkan primary key eksplisit sengaja melewati
     * BranchScope: konteks dapat sedang dibungkus runWith dengan scope
     * subjek (pola T7/T8/B/E), sementara aktor yang sah boleh
     * level-company (branch_id null) atau platform (company_id null)
     * terhadap subjek branch-spesifik. Tanpa bypass ini identitas
     * aktor seperti itu tersaring hilang oleh scope subjek dan baris
     * audit/keputusan kehilangan actor_id.
     */
    public function user(): ?User
    {
        if ($this->userId !== null) {
            /** @var ?User $user */
            $user = User::query()
                ->withoutGlobalScope(BranchScope::class)
                ->find($this->userId);

            return $user;
        }

        $authUser = auth()->user();

        return $authUser instanceof User ? $authUser : null;
    }

    public function companyId(): ?int
    {
        return $this->companyId;
    }

    /**
     * Null berarti semua cabang dalam company (Direksi / tanpa konteks).
     */
    public function branchId(): ?int
    {
        return $this->branchId;
    }

    public function set(?int $companyId, ?int $branchId, ?int $userId = null): void
    {
        $this->companyId = $companyId;
        $this->branchId = $branchId;
        $this->userId = $userId;
    }

    public function runWith(?int $companyId, ?int $branchId, ?int $userId, callable $fn): mixed
    {
        $previousCompanyId = $this->companyId;
        $previousBranchId = $this->branchId;
        $previousUserId = $this->userId;

        $this->set($companyId, $branchId, $userId);

        try {
            /** @var Closure $fn */
            return $fn();
        } finally {
            $this->set($previousCompanyId, $previousBranchId, $previousUserId);
        }
    }
}
