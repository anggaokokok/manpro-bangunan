<?php

namespace App\Domains\Engineering\Data;

/**
 * Hasil CPM satu task (read-only, dihitung on-demand oleh
 * CpmService; tidak pernah dipersist). Semua tanggal
 * bergranularitas Y-m-d.
 */
final readonly class CpmTaskResult
{
    public function __construct(
        public int $taskId,
        public string $code,
        public string $earlyStart,
        public string $earlyFinish,
        public string $lateStart,
        public string $lateFinish,
        public int $totalFloatDays,
        public bool $isCritical,
    ) {}
}
