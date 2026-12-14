<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trigger DB append-only `audit_logs` (Task 10 butir h, keputusan
 * brief: trigger migrasi kondisional, bukan REVOKE deploy).
 * `up()` hanya berjalan pada driver pgsql; pada driver lain
 * (sqlite saat test) migrasi ini no-op penuh. Trigger menolak
 * UPDATE/DELETE level DB di atas penolakan aplikasi existing
 * (`AuditLog` model LogicException tidak diubah), mengikuti
 * tabelnya di semua lingkungan pgsql termasuk dump/restore.
 * `down()` menjatuhkan trigger+function yang dibuatnya (pgsql
 * saja).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.reject_audit_logs_mutation() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'audit_logs append-only'; END; $$
SQL);

        DB::statement('DROP TRIGGER IF EXISTS audit_logs_append_only ON audit_logs');

        DB::statement('CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION public.reject_audit_logs_mutation()');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS audit_logs_append_only ON audit_logs');
        DB::statement('DROP FUNCTION IF EXISTS public.reject_audit_logs_mutation()');
    }
};
