<?php

namespace App\Domains\Platform\Approvals\Services;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;
use App\Domains\Platform\Support\BranchScope;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

/**
 * Delegasi dasar kewenangan persetujuan per company.
 *
 * Delegasi hanya menambah jalur peran pada ApprovalService; ia
 * tidak melewati larangan self-approval (termasuk bertindak atas
 * nama maker) maupun cek scope company/branch aktor di service itu.
 */
class ApprovalDelegationService
{
    public function __construct(
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * @throws ValidationException Bila jendela waktu tidak valid atau delegator == delegate
     */
    // Parameter DateTimeInterface (bukan DateTimeImmutable persis
    // Interfaces): test brief memanggil grant() dengan now()
    // (Carbon), yang mengimplementasikan DateTimeInterface tetapi
    // bukan subclass DateTimeImmutable.
    public function grant(int $companyId, int $delegatorId, int $delegateId, DateTimeInterface $from, DateTimeInterface $to): ApprovalDelegation
    {
        if ($delegatorId === $delegateId) {
            throw ValidationException::withMessages([
                'delegate_id' => ['Delegator dan delegate tidak boleh user yang sama.'],
            ]);
        }

        if ($to <= $from) {
            throw ValidationException::withMessages([
                'valid_to' => ['Akhir delegasi harus setelah awal delegasi.'],
            ]);
        }

        $contextUserId = $this->companyContext->user()?->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            null,
            $contextUserId !== null ? (int) $contextUserId : null,
            static fn (): ApprovalDelegation => ApprovalDelegation::query()->create([
                'company_id' => $companyId,
                'delegator_id' => $delegatorId,
                'delegate_id' => $delegateId,
                'valid_from' => $from,
                'valid_to' => $to,
                'is_active' => true,
            ]),
        );
    }

    /**
     * Cabut delegasi (is_active false); baris tetap ada sebagai jejak.
     */
    public function revoke(int $delegationId): void
    {
        $delegation = ApprovalDelegation::query()->findOrFail($delegationId);

        $contextUserId = $this->companyContext->user()?->getAuthIdentifier();

        $this->companyContext->runWith(
            (int) $delegation->company_id,
            null,
            $contextUserId !== null ? (int) $contextUserId : null,
            static function () use ($delegation): void {
                $delegation->is_active = false;
                $delegation->save();
            },
        );
    }

    /**
     * Delegasi aktif yang memberi $userId kewenangan $roleName pada
     * company itu saat ini: delegate = userId, jendela waktu
     * mencakup sekarang, is_active, dan delegator saat ini memiliki
     * peran tersebut. Selain itu null.
     */
    public function authorityFor(int $userId, string $roleName, int $companyId): ?ApprovalDelegation
    {
        $now = now();

        $delegations = ApprovalDelegation::query()
            ->where('company_id', $companyId)
            ->where('delegate_id', $userId)
            ->where('is_active', true)
            ->where('valid_from', '<=', $now)
            ->where('valid_to', '>=', $now)
            ->orderBy('id')
            ->get();

        foreach ($delegations as $delegation) {
            // Lookup delegator tanpa BranchScope: konteks pemanggil
            // (mis. cabang pengaju) tidak boleh menyembunyikan
            // delegator dari company yang sama di cabang lain/null.
            $delegator = User::query()
                ->withoutGlobalScope(BranchScope::class)
                ->find((int) $delegation->delegator_id);

            if ($delegator !== null && $delegator->hasRole($roleName)) {
                return $delegation;
            }
        }

        return null;
    }
}
