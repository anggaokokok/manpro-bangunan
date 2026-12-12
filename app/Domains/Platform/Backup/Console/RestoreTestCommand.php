<?php

namespace App\Domains\Platform\Backup\Console;

use App\Domains\Platform\Backup\Services\BackupService;
use Illuminate\Console\Command;

/**
 * Artisan platform:restore-test {backupKey} — pulihkan backup ke
 * database uji manpro_restore_test dan cetak ringkasannya.
 */
class RestoreTestCommand extends Command
{
    protected $signature = 'platform:restore-test {backupKey}';

    protected $description = 'Uji restore backup ke database manpro_restore_test';

    public function handle(BackupService $service): int
    {
        $result = $service->restoreToTestDatabase((string) $this->argument('backupKey'));

        foreach ($result as $name => $value) {
            $this->line("{$name}: {$value}");
        }

        return self::SUCCESS;
    }
}
