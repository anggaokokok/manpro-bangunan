<?php

namespace App\Domains\Platform\Periods\Services;

use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Penguncian periode akuntansi yang fail-closed.
 *
 * ensureOpen memeriksa hierarki periode untuk company x tahun/bulan
 * tanggalnya dari spesifik ke umum — (branch, project), (branch, ALL),
 * (ALL, project), (ALL, ALL) — dicocokkan lewat branch_key/project_key
 * ('ALL' = level company). Bila kandidat mana pun bukan Open,
 * posting ditolak PERIOD_CLOSED (periode umum yang terkunci menutup
 * semua scope di bawahnya, walau baris spesifiknya masih Open); bila
 * tidak ada kandidat sama sekali, PERIOD_NOT_DEFINED; bila semua
 * kandidat yang ada Open, baris paling spesifik dikembalikan.
 *
 * lock() adalah satu-satunya transisi Open -> Closed; tidak ada method
 * unlock. Service ini mengasumsikan pemanggil sudah terautorisasi
 * (gerbang permission/scope ada di policy/resource Filament, ruling
 * preflight P-26); actorId dicatat sebagai locked_by dan aktor audit.
 */
class PeriodLockService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Kembalikan baris periode Open paling spesifik yang menaungi
     * tanggal dalam hierarki (branch, project) → (branch, ALL) →
     * (ALL, project) → (ALL, ALL), atau gagal tertutup: tidak ada
     * kandidat sama sekali → PERIOD_NOT_DEFINED; kandidat mana pun
     * bukan Open → PERIOD_CLOSED.
     *
     * @throws DomainException PERIOD_NOT_DEFINED bila tidak ada kandidat periode untuk tanggal itu; PERIOD_CLOSED bila ada kandidat bukan Open
     */
    public function ensureOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): ProjectPeriod
    {
        $rows = ProjectPeriod::query()
            ->where('company_id', $companyId)
            ->where('year', (int) $date->format('Y'))
            ->where('month', (int) $date->format('m'))
            ->get()
            ->keyBy(static fn (ProjectPeriod $period): string => $period->branch_key.'|'.$period->project_key);

        $branchKey = ProjectPeriod::branchKeyFor($branchId);
        $projectKey = ProjectPeriod::projectKeyFor($projectId);

        $candidateKeys = [
            $branchKey.'|'.$projectKey,
            $branchKey.'|ALL',
            'ALL|'.$projectKey,
            'ALL|ALL',
        ];

        $candidates = [];

        foreach (array_values(array_unique($candidateKeys)) as $key) {
            if ($rows->has($key)) {
                $candidates[] = $rows->get($key);
            }
        }

        if ($candidates === []) {
            throw new DomainException('PERIOD_NOT_DEFINED');
        }

        foreach ($candidates as $candidate) {
            if ($candidate->status !== ProjectPeriod::STATUS_OPEN) {
                throw new DomainException('PERIOD_CLOSED');
            }
        }

        return $candidates[0];
    }

    /**
     * Kunci satu periode: status Closed, locked_at/locked_by terisi, dan
     * tepat satu baris audit period_locked. Baris periode dikunci
     * lockForUpdate di dalam transaksi agar dua lock konkuren tidak sama-
     * sama lolos; audit generik updated ditekan lewat
     * suppressNextAuditLog() (prinsip satu baris per perubahan bisnis).
     *
     * @throws DomainException PERIOD_ALREADY_CLOSED bila periode sudah Closed
     */
    public function lock(int $periodId, int $actorId): ProjectPeriod
    {
        return DB::transaction(function () use ($periodId, $actorId): ProjectPeriod {
            $period = ProjectPeriod::query()->lockForUpdate()->findOrFail($periodId);

            if ($period->status === ProjectPeriod::STATUS_CLOSED) {
                throw new DomainException('PERIOD_ALREADY_CLOSED');
            }

            $beforeStatus = (string) $period->status;

            $period->status = ProjectPeriod::STATUS_CLOSED;
            $period->locked_at = now();
            $period->locked_by = $actorId;
            $period->suppressNextAuditLog();
            $period->save();

            // Kolom scope audit mengikuti company/branch periode (bukan
            // konteks pemanggil yang bisa kosong), seperti perbaikan
            // audit number_allocated Task 5; aktor tetap $actorId.
            $this->companyContext->runWith(
                (int) $period->company_id,
                $period->branch_id !== null ? (int) $period->branch_id : null,
                $actorId,
                function () use ($period, $beforeStatus, $actorId): void {
                    $this->auditLogger->log(
                        'period_locked',
                        ProjectPeriod::class,
                        (int) $period->id,
                        ['status' => $beforeStatus],
                        [
                            'status' => ProjectPeriod::STATUS_CLOSED,
                            'locked_at' => $period->locked_at->format('Y-m-d H:i:s'),
                            'locked_by' => $actorId,
                        ],
                        $actorId,
                    );
                },
            );

            return $period;
        });
    }

    /**
     * Benar hanya bila ensureOpen akan mengembalikan periode: periode
     * tidak terdefinisi dan periode Closed sama-sama tertutup (false).
     */
    public function isOpen(int $companyId, ?int $branchId, ?int $projectId, DateTimeImmutable $date): bool
    {
        try {
            $this->ensureOpen($companyId, $branchId, $projectId, $date);

            return true;
        } catch (DomainException) {
            return false;
        }
    }
}
