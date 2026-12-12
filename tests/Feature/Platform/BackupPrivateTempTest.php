<?php

namespace Tests\Feature\Platform;

use App\Domains\Platform\Backup\Services\BackupService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Paket C: plaintext dump/dekripsi backup wajib hidup hanya di dalam
 * direktori privat per-run (0700) sebagai berkas 0600, dan dibersihkan
 * rekursif — bukan di /tmp bersama dengan izin umask. Test ini
 * mengassert mode lewat helper privat service (tanpa PostgreSQL):
 * mode adalah kontrak keamanan yang justru ingin dibuktikan, dan
 * jalur sukses/gagal penuh dibuktikan BackupRestoreTest terpisah.
 */
class BackupPrivateTempTest extends TestCase
{
    public function test_private_temp_directory_and_files_have_private_modes_and_cleanup_removes_them(): void
    {
        $service = app(BackupService::class);

        $createDirectory = new ReflectionMethod($service, 'createPrivateTemporaryDirectory');
        $temporaryPaths = new ReflectionMethod($service, 'temporaryPaths');
        $removeDirectory = new ReflectionMethod($service, 'removeTemporaryDirectory');

        $directory = $createDirectory->invoke($service);

        try {
            $this->assertDirectoryExists($directory);
            $this->assertSame(0700, fileperms($directory) & 0777);

            [$dumpSql, $dumpEnc] = $temporaryPaths->invoke($service, $directory);

            foreach ([$dumpSql, $dumpEnc] as $path) {
                $this->assertFileExists($path);
                $this->assertSame(0600, fileperms($path) & 0777);
                $this->assertStringStartsWith($directory, $path);
            }
            // Helper tidak memakai tempnam+unlink di sys temp bersama:
            // direktori per-run berada di bawah storage/app.
            $this->assertStringStartsWith(storage_path('app/private-backup-tmp'), $directory);
        } finally {
            $removeDirectory->invoke($service, $directory);
        }

        $this->assertDirectoryDoesNotExist($directory);
    }
}
