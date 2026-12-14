<?php

namespace App\Domains\Notifications\Console;

use App\Domains\Notifications\Services\NotificationScanService;
use DateTimeImmutable;
use Illuminate\Console\Command;

/**
 * Artisan manpro:scan-notifications — menjalankan scan SLA
 * approval dan scan jaminan. Kegagalan channel adalah data log,
 * bukan kegagalan command; command selalu SUCCESS bila kedua
 * scan berjalan. Format --as-of ketat Y-m-d H:i:s (kosong = now()).
 */
class ScanNotificationsCommand extends Command
{
    protected $signature = 'manpro:scan-notifications {--as-of=}';

    protected $description = 'Scan notifikasi SLA approval dan kadaluarsa jaminan kontrak';

    public function handle(NotificationScanService $service): int
    {
        $asOf = $this->parseAsOf();
        if ($asOf === null) {
            $this->error('Format --as-of tidak valid; gunakan Y-m-d H:i:s (mis. 2026-06-15 12:00:00).');

            return self::FAILURE;
        }

        $slaCounts = $service->scanApprovalSla($asOf);
        $guaranteeCounts = $service->scanGuarantees($asOf);

        $this->line($this->formatCounts('SLA approval', $slaCounts));
        $this->line($this->formatCounts('Jaminan', $guaranteeCounts));

        return self::SUCCESS;
    }

    private function parseAsOf(): ?DateTimeImmutable
    {
        $option = $this->option('as-of');
        if ($option === null || trim((string) $option) === '') {
            return new DateTimeImmutable;
        }

        $option = (string) $option;
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $option);
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $option) {
            return null;
        }

        return $parsed;
    }

    /**
     * @param  array{scanned: int, sent: int, skipped: int, failed: int}  $counts
     */
    private function formatCounts(string $label, array $counts): string
    {
        return $label.': scanned='.$counts['scanned']
            .' sent='.$counts['sent']
            .' skipped='.$counts['skipped']
            .' failed='.$counts['failed'];
    }
}
