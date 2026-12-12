<?php

namespace App\Domains\Platform\Audit\Services;

use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Support\CompanyContext;
use Illuminate\Support\Collection;

class AuditLogger
{
    /**
     * Nama event kanonis Tahap 1: created, updated, deleted, submitted,
     * approved, rejected, superseded, criticality_changed, period_locked,
     * number_allocated. Daftar ini dokumentasi kontrak; log() tidak menolak
     * event di luar daftar agar task berikutnya tidak pecah saat menambah
     * event domainnya sendiri.
     */
    public function __construct(
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Tulis satu baris audit. company_id/branch_id diisi dari CompanyContext
     * bila tersedia; aktor hanya dari parameter (observer generik mengisi
     * aktor dari CompanyContext::user()).
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>|null  $context
     */
    public function log(string $event, string $auditableType, int $auditableId, ?array $before, ?array $after, ?int $actorId = null, ?array $context = null): AuditLog
    {
        return AuditLog::query()->create([
            'company_id' => $this->companyContext->companyId(),
            'branch_id' => $this->companyContext->branchId(),
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'event' => $event,
            'before' => $before,
            'after' => $after,
            'actor_id' => $actorId,
            'context' => $context,
        ]);
    }

    /**
     * @return Collection<int, AuditLog>
     */
    public function forModel(string $auditableType, int $auditableId): Collection
    {
        return AuditLog::query()
            ->where('auditable_type', $auditableType)
            ->where('auditable_id', $auditableId)
            ->orderBy('id')
            ->get();
    }
}
