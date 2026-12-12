<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Timestamp ketat sesudah ...000067 (FK penutup opname pada
        // progress_entries); tabel antrean konflik sinkronisasi
        // offline Task 6 Tahap 5. Satu baris per identitas sinkron
        // yang gagal diproses, untuk koreksi manual manusia —
        // sinkron sendiri tidak pernah menulis data lapangan lewat
        // baris ini.
        Schema::create('field_sync_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek konteks item; nullable karena konflik lintas
            // scope dicatat atas company aktor tanpa menunjuk
            // proyek milik company lain.
            $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
            // Pengirim item yang konflik (FK users).
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            // Identitas klien item; unique komposit
            // (company_id, client_uuid) per ruling K4 — UUID yang
            // sama antar-company adalah item berbeda, dan baris
            // konflik tidak boleh dikembalikan lintas company.
            $table->char('client_uuid', 36);
            // Kode exception penyebab (mis. PERIOD_CLOSED,
            // PROGRESS_VOLUME_EXCEEDED, AUTHORIZATION_FAILED) atau
            // nama field ValidationException pertama.
            $table->string('reason_code');
            // Ringkasan payload item tanpa isi berkas (nama file,
            // tipe, ukuran) untuk koreksi manual.
            $table->json('payload')->nullable();
            // Open|Resolved (konstanta STATUS_* pada model);
            // Resolved hanya lewat FieldSyncService::
            // resolveConflict (penandaan, tanpa mutasi data).
            $table->string('status')->default('Open');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'client_uuid']);
            $table->index(['company_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('field_sync_conflicts');
    }
};
