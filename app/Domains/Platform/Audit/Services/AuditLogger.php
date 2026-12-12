<?php

namespace App\Domains\Platform\Audit\Services;

use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Support\CompanyContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class AuditLogger
{
    /**
     * Kunci kredensial yang selalu dibuang dari payload manual apa pun
     * bentuk subjeknya.
     *
     * @var list<string>
     */
    private const CREDENTIAL_DENYLIST = ['password', 'remember_token'];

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
     * Sebelum persist, payload before/after disaring di titik ini: kunci
     * kredensial denylist selalu dibuang, ditambah kunci $hidden model
     * subjek bila $auditableType adalah class-string model Eloquent.
     * Batas jalur manual: signature hanya membawa class-string subjek,
     * sehingga $hidden dinamis per-instance (makeHidden) tidak terlihat;
     * payload observer generik tidak terpengaruh batas ini karena
     * payloadnya sudah tersaring per-instance sebelum log() dipanggil.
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
            'before' => $this->stripSensitiveKeys($auditableType, $before),
            'after' => $this->stripSensitiveKeys($auditableType, $after),
            'actor_id' => $actorId,
            'context' => $context,
        ]);
    }

    /**
     * Buang kunci top-level yang terlarang dari satu payload audit.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function stripSensitiveKeys(string $auditableType, ?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        $forbiddenKeys = self::CREDENTIAL_DENYLIST;

        if (class_exists($auditableType) && is_subclass_of($auditableType, Model::class)) {
            try {
                $forbiddenKeys = [...$forbiddenKeys, ...(new $auditableType)->getHidden()];
            } catch (\Throwable) {
                // Subjek tidak dapat diinstansiasi tanpa argumen: andalkan
                // denylist kredensial saja (lihat batas di docblock log()).
            }
        }

        return array_diff_key($payload, array_flip($forbiddenKeys));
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
