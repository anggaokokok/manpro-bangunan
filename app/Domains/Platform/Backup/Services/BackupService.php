<?php

namespace App\Domains\Platform\Backup\Services;

use DomainException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Backup basis data terenkripsi terjadwal + uji restore (Task 12).
 *
 * Algoritma yang dikunci plan: (1) pg_dump basis data aktif ke file
 * SQL sementara; (2) enkripsi AES-256-CBC OpenSSL (-salt -pbkdf2)
 * menjadi backups/{YYYY}/{MM}/{timestamp}-manpro.sql.enc di disk
 * s3-backup; (3) manifest JSON plain pendamping (tanggal, daftar
 * tabel, jumlah baris companies) pada kunci yang sama tanpa .enc.
 *
 * Fail-closed: run() menolak berjalan bila BACKUP_MIRROR_FILES != 1
 * (bucket mirror belum dikonfigurasi operator) dan bila kunci
 * enkripsi kosong; restore menolak database tujuan selain
 * manpro_restore_test sebelum schema apa pun dikosongkan. Tidak ada
 * kredensial hardcoded — semua dari env/konfigurasi koneksi.
 */
class BackupService
{
    private const TARGET_DATABASE = 'manpro_restore_test';

    private const ENCRYPTION_ALGORITHM = '-aes-256-cbc';

    /**
     * Dump + enkripsi + manifest (+ mirror file bila dikonfigurasi).
     *
     * @return string Kunci backup terenkripsi di disk s3-backup
     *
     * @throws DomainException BACKUP_FILE_MIRROR_NOT_CONFIGURED bila BACKUP_MIRROR_FILES != 1; BACKUP_ENCRYPTION_KEY_NOT_CONFIGURED bila kunci env kosong
     * @throws RuntimeException Bila proses eksternal gagal
     */
    public function run(): string
    {
        if ($this->envValue('BACKUP_MIRROR_FILES', '0') !== '1') {
            throw new DomainException('BACKUP_FILE_MIRROR_NOT_CONFIGURED');
        }

        $encryptionKey = $this->requireEncryptionKey();
        $connection = $this->sourceConnectionName();
        $timestamp = now()->format('YmdHis');
        $backupKey = sprintf('backups/%s/%s/%s-manpro.sql.enc', now()->format('Y'), now()->format('m'), $timestamp);

        $temporaryDirectory = $this->createPrivateTemporaryDirectory();

        try {
            [$dumpSql, $dumpEnc] = $this->temporaryPaths($temporaryDirectory);
            $this->dumpDatabase($connection, $dumpSql);
            $this->encryptFile($dumpSql, $dumpEnc, $encryptionKey);
            $this->putFile($this->backupDisk(), $backupKey, $dumpEnc);
            $this->writeManifest($connection, $backupKey);
            $this->mirrorApplicationBucket($timestamp);

            return $backupKey;
        } finally {
            $this->removeTemporaryDirectory($temporaryDirectory);
        }
    }

    /**
     * Dekripsi backup lalu muat ke database uji manpro_restore_test.
     *
     * Urutan wajib: nama database divalidasi PALING PERTAMA (fail-
     * closed sebelum schema apa pun disentuh), dekripsi berhasil
     * sebelum schema public dikosongkan.
     *
     * @return array{database: string, tables: int, companies: int}
     *
     * @throws DomainException BACKUP_RESTORE_TARGET_NOT_ALLOWED bila database tujuan bukan manpro_restore_test; BACKUP_ENCRYPTION_KEY_NOT_CONFIGURED bila kunci env kosong
     * @throws RuntimeException Bila backup tidak ditemukan atau proses eksternal gagal
     */
    public function restoreToTestDatabase(string $backupKey): array
    {
        $connection = $this->connectionConfig('pgsql_restore');

        if (($connection['database'] ?? null) !== self::TARGET_DATABASE) {
            throw new DomainException('BACKUP_RESTORE_TARGET_NOT_ALLOWED');
        }

        $encryptionKey = $this->requireEncryptionKey();

        if (! $this->backupDisk()->exists($backupKey)) {
            throw new RuntimeException('Berkas backup tidak ditemukan: '.$backupKey);
        }

        $temporaryDirectory = $this->createPrivateTemporaryDirectory();

        try {
            [$dumpSql, $dumpEnc] = $this->temporaryPaths($temporaryDirectory);
            $this->copyBackupToFile($backupKey, $dumpEnc);
            $this->decryptFile($dumpEnc, $dumpSql, $encryptionKey);
            $this->emptyPublicSchema();
            $this->loadDump($connection, $dumpSql);
        } finally {
            $this->removeTemporaryDirectory($temporaryDirectory);
        }

        DB::purge('pgsql_restore');

        return [
            'database' => self::TARGET_DATABASE,
            'tables' => $this->tableCount(),
            'companies' => (int) DB::connection('pgsql_restore')->table('companies')->count(),
        ];
    }

    private function dumpDatabase(string $connection, string $targetPath): void
    {
        $config = $this->connectionConfig($connection);

        $this->runProcess($this->binary('PGDUMP_BINARY', 'pg_dump'), [
            '--host='.$config['host'],
            '--port='.(string) $config['port'],
            '--username='.$config['username'],
            '--dbname='.$config['database'],
            '--file='.$targetPath,
            '--no-owner',
            '--no-privileges',
        ], ['PGPASSWORD' => (string) ($config['password'] ?? '')]);
    }

    private function loadDump(array $config, string $dumpPath): void
    {
        $this->runProcess($this->binary('PSQL_BINARY', 'psql'), [
            '--host='.$config['host'],
            '--port='.(string) $config['port'],
            '--username='.$config['username'],
            '--dbname='.$config['database'],
            '--file='.$dumpPath,
            '--no-password',
            '--set=ON_ERROR_STOP=1',
        ], ['PGPASSWORD' => (string) ($config['password'] ?? '')]);
    }

    private function encryptFile(string $inputPath, string $outputPath, string $encryptionKey): void
    {
        $this->runProcess($this->binary('OPENSSL_BINARY', 'openssl'), [
            'enc', self::ENCRYPTION_ALGORITHM, '-salt', '-pbkdf2',
            '-in', $inputPath, '-out', $outputPath,
            '-pass', 'env:BACKUP_ENCRYPTION_KEY',
        ], ['BACKUP_ENCRYPTION_KEY' => $encryptionKey]);
    }

    private function decryptFile(string $inputPath, string $outputPath, string $encryptionKey): void
    {
        $this->runProcess($this->binary('OPENSSL_BINARY', 'openssl'), [
            'enc', '-d', self::ENCRYPTION_ALGORITHM, '-salt', '-pbkdf2',
            '-in', $inputPath, '-out', $outputPath,
            '-pass', 'env:BACKUP_ENCRYPTION_KEY',
        ], ['BACKUP_ENCRYPTION_KEY' => $encryptionKey]);
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function runProcess(string $binary, array $args, array $env = []): void
    {
        $process = new Process([$binary, ...$args], null, [
            'PATH' => (string) getenv('PATH'),
            ...$env,
        ]);
        $process->setTimeout(600);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'Perintah %s gagal (exit %s): %s',
                basename($binary),
                $process->getExitCode() ?? '?',
                trim($process->getErrorOutput()) ?: trim($process->getOutput())
            ));
        }
    }

    private function writeManifest(string $connection, string $backupKey): void
    {
        $manifest = [
            'date' => now()->toDateString(),
            'tables' => $this->tableNames($connection),
            'companies' => (int) DB::connection($connection)->table('companies')->count(),
        ];

        $this->backupDisk()->put(
            substr($backupKey, 0, -strlen('.enc')),
            (string) json_encode($manifest)
        );
    }

    private function mirrorApplicationBucket(string $timestamp): void
    {
        $source = Storage::disk('s3');

        foreach ($source->allFiles() as $path) {
            $stream = $source->readStream($path);

            if ($stream === false) {
                throw new RuntimeException('Tidak dapat membaca berkas bucket aplikasi: '.$path);
            }

            try {
                $this->backupDisk()->put("backups/files/{$timestamp}/{$path}", $stream);
            } finally {
                fclose($stream);
            }
        }
    }

    private function copyBackupToFile(string $backupKey, string $targetPath): void
    {
        $stream = $this->backupDisk()->readStream($backupKey);
        $target = fopen($targetPath, 'wb');

        if ($stream === false || $target === false) {
            throw new RuntimeException('Tidak dapat menyalin backup ke berkas sementara: '.$backupKey);
        }

        try {
            stream_copy_to_stream($stream, $target);
        } finally {
            fclose($stream);
            fclose($target);
        }
    }

    private function putFile(Filesystem $disk, string $key, string $path): void
    {
        $stream = fopen($path, 'rb');

        if ($stream === false) {
            throw new RuntimeException('Tidak dapat membaca berkas sementara: '.$path);
        }

        try {
            $disk->put($key, $stream);
        } finally {
            fclose($stream);
        }
    }

    private function emptyPublicSchema(): void
    {
        DB::connection('pgsql_restore')->statement('DROP SCHEMA public CASCADE');
        DB::connection('pgsql_restore')->statement('CREATE SCHEMA public');
    }

    /**
     * Koneksi sumber dump: default aktif bila driver-nya pgsql,
     * selain itu koneksi pgsql terkonfigurasi.
     */
    private function sourceConnectionName(): string
    {
        $default = (string) config('database.default');
        $driver = config("database.connections.{$default}.driver");

        return $driver === 'pgsql' ? $default : 'pgsql';
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionConfig(string $connection): array
    {
        /** @var array<string, mixed> $config */
        $config = config("database.connections.{$connection}");

        return $config;
    }

    /**
     * @return list<string>
     */
    private function tableNames(string $connection): array
    {
        $rows = DB::connection($connection)->select(
            "select tablename from pg_tables where schemaname = 'public' order by tablename"
        );

        return array_map(static fn (object $row): string => (string) $row->tablename, $rows);
    }

    private function tableCount(): int
    {
        $row = DB::connection('pgsql_restore')->selectOne(
            "select count(*) as total from pg_tables where schemaname = 'public'"
        );

        return (int) $row->total;
    }

    private function requireEncryptionKey(): string
    {
        $key = $this->envValue('BACKUP_ENCRYPTION_KEY');

        if ($key === '') {
            throw new DomainException('BACKUP_ENCRYPTION_KEY_NOT_CONFIGURED');
        }

        return $key;
    }

    private function envValue(string $name, string $default = ''): string
    {
        $value = getenv($name);

        if ($value === false || $value === '') {
            $value = env($name, $default);
        }

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function binary(string $envName, string $default): string
    {
        return $this->envValue($envName, $default);
    }

    private function backupDisk(): Filesystem
    {
        return Storage::disk('s3-backup');
    }

    /**
     * Satu direktori temp privat per-run: dibuat 0700 di bawah
     * storage/app/private-backup-tmp (bukan /tmp bersama), sehingga
     * plaintext dump/dekripsi tidak pernah terekspos izin umask/shared
     * temp selama proses eksternal berjalan. Mode dipaksa eksplisit
     * (mkdir tunduk pada umask, chmod menegakkannya).
     */
    private function createPrivateTemporaryDirectory(): string
    {
        $baseDirectory = storage_path('app/private-backup-tmp');

        if (! is_dir($baseDirectory) && ! @mkdir($baseDirectory, 0700, true) && ! is_dir($baseDirectory)) {
            throw new RuntimeException('Tidak dapat membuat direktori temp privat backup: '.$baseDirectory);
        }

        @chmod($baseDirectory, 0700);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $directory = $baseDirectory.'/run-'.bin2hex(random_bytes(8));

            if (@mkdir($directory, 0700)) {
                @chmod($directory, 0700);

                return $directory;
            }
        }

        throw new RuntimeException('Tidak dapat membuat direktori temp privat backup per-run.');
    }

    /**
     * Buat kedua berkas target (SQL plaintext + terenkripsi) di dalam
     * direktori privat dengan mode 0600 SEBELUM proses eksternal
     * berjalan — tanpa pola tempnam+unlink+recreate yang membuka
     * jendela perlombaan/izin umask. Proses eksternal menimpa berkas
     * yang sudah ada, sehingga mode 0600 dipertahankan.
     *
     * @return array{0: string, 1: string} [path SQL, path terenkripsi]
     */
    private function temporaryPaths(string $directory): array
    {
        $dumpSql = $directory.'/dump.sql';
        $dumpEnc = $directory.'/dump.sql.enc';

        $this->createPrivateFile($dumpSql);
        $this->createPrivateFile($dumpEnc);

        return [$dumpSql, $dumpEnc];
    }

    private function createPrivateFile(string $path): void
    {
        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            throw new RuntimeException('Tidak dapat membuat berkas temp privat backup: '.$path);
        }

        fclose($handle);
        @chmod($path, 0600);
    }

    /**
     * Cleanup rekursif direktori temp per-run (berkas + direktori),
     * dipanggil di finally untuk jalur sukses maupun gagal.
     */
    private function removeTemporaryDirectory(string $directory): void
    {
        if (is_file($directory) || is_link($directory)) {
            @unlink($directory);

            return;
        }

        if (! is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->removeTemporaryDirectory($directory.'/'.$entry);
            }
        }

        @rmdir($directory);
    }
}
