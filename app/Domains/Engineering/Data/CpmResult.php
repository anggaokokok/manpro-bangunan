<?php

namespace App\Domains\Engineering\Data;

/**
 * Hasil CPM satu proyek (read-only, dihitung on-demand oleh
 * CpmService; tidak pernah dipersist — yang disnapshot per
 * revisi adalah kurva-S dari tanggal rencana pada Task 10).
 *
 * $tasks terurut early start, lalu code, lalu id.
 * $criticalPathTaskIds memuat semua task ber-totalFloatDays
 * === 0 dalam urutan yang sama, termasuk beberapa jalur
 * kritis sejajar sama panjang sekaligus.
 */
final readonly class CpmResult
{
    /**
     * @param  list<CpmTaskResult>  $tasks
     * @param  list<int>  $criticalPathTaskIds
     */
    public function __construct(
        public array $tasks,
        public array $criticalPathTaskIds,
        public ?string $projectFinishDate,
        public int $totalDurationDays,
    ) {}
}
