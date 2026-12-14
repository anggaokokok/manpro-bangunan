<?php

namespace Tests\Feature\Platform;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Trigger DB append-only audit_logs (Task 10 butir h): migrasi
 * kondisional pgsql memasang trigger BEFORE UPDATE OR DELETE yang
 * menolak mutasi; di sqlite migrasi no-op dan test ini skip
 * eksplisit dengan alasan (pola BackupRestoreTest). Level aplikasi
 * AuditLog (LogicException) tidak diubah task ini.
 */
class AuditLogDbTriggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_log_update_and_delete_are_rejected_by_database_trigger(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver !== 'pgsql') {
            $this->markTestSkipped('Trigger audit DB hanya untuk PostgreSQL (driver saat ini: '.$driver.')');
        }

        // Satu transaksi luar yang di-rollback di akhir: tidak ada
        // cleanup DELETE yang melanggar trigger-nya sendiri. Tiap
        // percobaan mutasi dibungkus transaksi bersarang (savepoint
        // pgsql) agar transaksi luar tetap hidup sesudah exception.
        DB::beginTransaction();

        try {
            $auditId = DB::table('audit_logs')->insertGetId([
                'company_id' => null,
                'branch_id' => null,
                'auditable_type' => 'TriggerProbe',
                'auditable_id' => 1,
                'event' => 'created',
                'before' => null,
                'after' => null,
                'actor_id' => null,
                'context' => null,
                'created_at' => now(),
            ]);
            $this->assertNotNull($auditId);

            try {
                DB::transaction(static function () use ($auditId): void {
                    DB::table('audit_logs')->where('id', $auditId)->update(['event' => 'tampered']);
                });
                $this->fail('UPDATE audit_logs harus ditolak trigger DB.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('audit_logs append-only', $e->getMessage());
            }

            try {
                DB::transaction(static function () use ($auditId): void {
                    DB::table('audit_logs')->where('id', $auditId)->delete();
                });
                $this->fail('DELETE audit_logs harus ditolak trigger DB.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('audit_logs append-only', $e->getMessage());
            }

            // INSERT tetap diizinkan (append-only, bukan read-only).
            $this->assertSame(
                'created',
                (string) DB::table('audit_logs')->where('id', $auditId)->value('event'),
            );
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, DB::table('audit_logs')
            ->where('auditable_type', 'TriggerProbe')
            ->count());
    }
}
