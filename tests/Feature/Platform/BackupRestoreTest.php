<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Company;
use App\Domains\Platform\Backup\Services\BackupService;
use DomainException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bukti backup terenkripsi + restore (Task 12, spec §12 Tahap 1).
 *
 * Harness SENGAJA non-transactional (ruling preflight T12): marker
 * harus ter-commit nyata di PostgreSQL utama agar proses eksternal
 * pg_dump bisa melihatnya; RefreshDatabase/transaksi test dilarang
 * untuk data yang akan di-dump. Algoritma produksi tetap pg_dump
 * eksternal persis seperti operasional.
 */
class BackupRestoreTest extends TestCase
{
    private const MARKER_NAME = 'PT Penanda Restore';

    /** @var array<string, string|false> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        $missing = $this->missingPrerequisites();

        if ($missing !== []) {
            $this->markTestSkipped('Prasyarat backup hilang: '.implode('; ', $missing));
        }

        $this->configurePostgresConnections();
        $this->migrateMainDatabase();
        $this->deleteMarkerCompanies();

        foreach (['BACKUP_ENCRYPTION_KEY', 'BACKUP_MIRROR_FILES', 'PGDUMP_BINARY', 'PSQL_BINARY', 'OPENSSL_BINARY'] as $name) {
            $this->originalEnv[$name] = getenv($name);
        }

        // Kunci uji lokal saja; produksi wajib dari env rahasia operator.
        $this->setBackupEnv('BACKUP_ENCRYPTION_KEY', 'kunci-uji-backup-task12');
        // Ruling T12: jalur mirror diuji dengan bucket test (fake).
        $this->setBackupEnv('BACKUP_MIRROR_FILES', '1');

        Storage::fake('s3');
        Storage::fake('s3-backup');
    }

    protected function tearDown(): void
    {
        $this->deleteMarkerCompanies();

        foreach ($this->originalEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                $this->setBackupEnv($name, $value);
            }
        }

        parent::tearDown();
    }

    public function test_backup_then_restore_test_brings_back_the_marker_company(): void
    {
        $marker = Company::factory()->create(['name' => self::MARKER_NAME]);
        $this->assertBackupPrerequisitesAvailable();
        Storage::disk('s3')->put('documents/penanda.txt', 'isi penanda mirror');

        $exit = Artisan::call('platform:backup');
        $this->assertSame(0, $exit);
        $key = trim(Artisan::output()); // kunci backup tercetak sebagai satu baris terakhir
        $this->assertNotSame('', $key);
        $this->assertMatchesRegularExpression('#^backups/\d{4}/\d{2}/\d+-manpro\.sql\.enc$#', $key);
        Storage::disk('s3-backup')->assertExists($key);

        // Manifest plain pendamping berisi tanggal, daftar tabel, dan
        // jumlah baris companies; dump terenkripsi tidak boleh memuat
        // marker dalam bentuk teks terang.
        $manifestKey = substr($key, 0, -strlen('.enc'));
        Storage::disk('s3-backup')->assertExists($manifestKey);
        $this->assertStringNotContainsString(self::MARKER_NAME, (string) Storage::disk('s3-backup')->get($key));
        $manifest = json_decode((string) Storage::disk('s3-backup')->get($manifestKey), true);
        $this->assertIsArray($manifest);
        $this->assertArrayHasKey('date', $manifest);
        $this->assertContains('companies', $manifest['tables']);
        $this->assertGreaterThanOrEqual(1, (int) $manifest['companies']);

        // Jalur mirror aktif: isi bucket aplikasi tersalin ke prefix
        // backups/files/{timestamp}/ pada disk backup.
        $this->assertSame(1, preg_match('#^backups/\d{4}/\d{2}/(\d+)-manpro\.sql\.enc$#', $key, $matches));
        Storage::disk('s3-backup')->assertExists('backups/files/'.$matches[1].'/documents/penanda.txt');

        $exit = Artisan::call('platform:restore-test', ['backupKey' => $key]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('manpro_restore_test', Artisan::output());

        $count = DB::connection('pgsql_restore')
            ->table('companies')->where('name', self::MARKER_NAME)->count();
        $this->assertSame(1, $count);
        $this->assertNotNull($marker->id);
    }

    public function test_backup_fails_explicitly_when_file_mirror_is_not_configured(): void
    {
        // Default produksi .env.example adalah 0 sampai operator
        // mengonfigurasi bucket mirror; run() wajib gagal eksplisit.
        $this->setBackupEnv('BACKUP_MIRROR_FILES', '0');
        $before = Storage::disk('s3-backup')->allFiles();

        try {
            app(BackupService::class)->run();
            $this->fail('run() harus gagal bila BACKUP_MIRROR_FILES != 1.');
        } catch (DomainException $e) {
            $this->assertSame('BACKUP_FILE_MIRROR_NOT_CONFIGURED', $e->getMessage());
        }

        $this->assertSame($before, Storage::disk('s3-backup')->allFiles());
    }

    public function test_restore_refuses_to_empty_a_database_not_named_manpro_restore_test(): void
    {
        // Fail-closed: nama database tujuan salah dikonfigurasi tidak
        // boleh menyentuh DB utama/dev mana pun.
        config(['database.connections.pgsql_restore.database' => 'manpro']);
        DB::purge('pgsql_restore');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('BACKUP_RESTORE_TARGET_NOT_ALLOWED');

        app(BackupService::class)->restoreToTestDatabase('backups/2026/12/apa-saja-manpro.sql.enc');
    }

    private function assertBackupPrerequisitesAvailable(): void
    {
        $this->assertTrue($this->binaryAvailable($this->backupEnv('PGDUMP_BINARY', 'pg_dump')), 'Binary pg_dump tidak tersedia.');
        $this->assertTrue($this->binaryAvailable($this->backupEnv('PSQL_BINARY', 'psql')), 'Binary psql tidak tersedia.');
        $this->assertTrue($this->binaryAvailable($this->backupEnv('OPENSSL_BINARY', 'openssl')), 'Binary openssl tidak tersedia.');
        $this->assertNotNull(DB::connection('pgsql')->selectOne('select 1 as ok'));
        $this->assertSame('manpro_restore_test', DB::connection('pgsql_restore')->selectOne('select current_database() as db')->db);
    }

    /**
     * @return list<string>
     */
    private function missingPrerequisites(): array
    {
        $missing = [];

        foreach ([['PGDUMP_BINARY', 'pg_dump'], ['PSQL_BINARY', 'psql'], ['OPENSSL_BINARY', 'openssl']] as [$name, $default]) {
            if (! $this->binaryAvailable($this->backupEnv($name, $default))) {
                $missing[] = "binary {$default} tidak ditemukan";
            }
        }

        if ($missing === []) {
            $this->configurePostgresConnections();

            foreach (['pgsql', 'pgsql_restore'] as $connection) {
                try {
                    DB::connection($connection)->selectOne('select 1 as ok');
                } catch (\Throwable $e) {
                    $missing[] = "database {$connection} tidak terjangkau: {$e->getMessage()}";
                }
            }
        }

        return $missing;
    }

    /**
     * Arahkan koneksi pgsql/pgsql_restore test ke server PostgreSQL dev
     * nyata. phpunit.xml memaksa DB default sqlite :memory:, jadi nama
     * database dan default connection ditimpa eksplisit di sini; nilai
     * host/port/kredensial mengikuti default config + .env dev lokal.
     */
    private function configurePostgresConnections(): void
    {
        $source = [
            'driver' => 'pgsql',
            'host' => $this->backupEnv('DB_HOST', '127.0.0.1'),
            'port' => (int) $this->backupEnv('DB_PORT', '5433'),
            'database' => 'manpro',
            'username' => $this->backupEnv('DB_USERNAME', 'manpro'),
            'password' => $this->backupEnv('DB_PASSWORD', 'manpro'),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => $this->backupEnv('DB_SSLMODE', 'prefer'),
        ];

        $restore = [
            ...$source,
            'host' => $this->backupEnv('DB_RESTORE_HOST', $source['host']),
            'port' => (int) $this->backupEnv('DB_RESTORE_PORT', (string) $source['port']),
            'database' => 'manpro_restore_test',
            'username' => $this->backupEnv('DB_RESTORE_USERNAME', $source['username']),
            'password' => $this->backupEnv('DB_RESTORE_PASSWORD', $source['password']),
            'sslmode' => $this->backupEnv('DB_RESTORE_SSLMODE', $source['sslmode']),
        ];

        config([
            'database.connections.pgsql' => $source,
            'database.connections.pgsql_restore' => $restore,
            'database.default' => 'pgsql',
        ]);

        DB::purge('pgsql');
        DB::purge('pgsql_restore');
        DB::purge('sqlite');
    }

    private function migrateMainDatabase(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), trim(Artisan::output()));
    }

    private function deleteMarkerCompanies(): void
    {
        try {
            $ids = DB::connection('pgsql')->table('companies')
                ->where('name', self::MARKER_NAME)
                ->pluck('id');

            if ($ids->isEmpty()) {
                return;
            }

            DB::connection('pgsql')->table('branches')->whereIn('company_id', $ids)->delete();
            DB::connection('pgsql')->table('users')->whereIn('company_id', $ids)
                ->update(['company_id' => null, 'branch_id' => null]);
            try {
                DB::connection('pgsql')->table('audit_logs')
                    ->where('auditable_type', Company::class)
                    ->whereIn('auditable_id', $ids)->delete();
            } catch (\Throwable) {
                // Temuan integrasi Task 11: trigger append-only
                // audit_logs (Task 10) menolak DELETE di pgsql —
                // baris audit memang tidak boleh dihapus. Kegagalan
                // best-effort ini tidak boleh menggagalkan cleanup
                // marker company di bawah (referensi audit bersifat
                // polymorphic; company_id baris audit marker pada
                // harness ini null).
            }
            DB::connection('pgsql')->table('companies')->whereIn('id', $ids)->delete();
        } catch (\Throwable) {
            // DB belum termigrasi/terjangkau saat cleanup awal: tidak ada
            // marker yang bisa ditinggalkan pada titik itu.
        }
    }

    private function setBackupEnv(string $name, string $value): void
    {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    private function backupEnv(string $name, string $default): string
    {
        $value = getenv($name);

        if ($value === false || $value === '') {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? env($name);
        }

        return $value !== null && (string) $value !== '' ? (string) $value : $default;
    }

    private function binaryAvailable(string $binary): bool
    {
        if (str_contains($binary, '/')) {
            return is_executable($binary);
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory.'/'.$binary)) {
                return true;
            }
        }

        return false;
    }
}
