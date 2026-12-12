<?php

namespace App\Domains\Platform\Backup\Console;

use App\Domains\Platform\Backup\Services\BackupService;
use Illuminate\Console\Command;

/**
 * Artisan platform:backup — kunci backup adalah satu-satunya baris
 * output agar dapat dikonsumsi pemanggil secara terprogram.
 */
class BackupCommand extends Command
{
    protected $signature = 'platform:backup';

    protected $description = 'Buat backup basis data terenkripsi ke disk s3-backup';

    public function handle(BackupService $service): int
    {
        $this->line($service->run());

        return self::SUCCESS;
    }
}
