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
        // Timestamp ketat sesudah equipment_entries (...000064).
        // FK daily_reports (...000062) lahir lebih awal.
        Schema::create('progress_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Baris adalah milik header laporan harian: cascade
            // mengikuti pola manpower_entries/equipment_entries.
            $table->foreignId('daily_report_id')->constrained('daily_reports')->cascadeOnDelete();
            // Riwayat progres per item RAB: restrict mengikuti pola
            // baris MRQ — item yang sudah diprogreskan tidak boleh
            // hilang dari bawahnya.
            $table->foreignId('rab_item_id')->constrained('rab_items')->restrictOnDelete();
            // Kelompok opname (per ruling K1 dibuat TANPA FK
            // constraint di task ini): tabel opname_periods lahir
            // Task 4, yang menambahkan FK penutup sesudahnya.
            // Kolom tetap terindeks; selalu null di Task 2-3.
            $table->unsignedBigInteger('opname_period_id')->nullable()->index();
            // Pengukur progres (aktor pembuat atau user terpilih
            // yang tervalidasi service terhadap company proyek).
            $table->foreignId('measured_by')->constrained('users')->restrictOnDelete();
            // Pengesah progres saat Approved (diisi Task 5).
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('progress_date');
            // Volume periode, skala 4 pola RabItem.volume (bcmath
            // di service; > 0).
            $table->decimal('period_volume', 18, 4);
            // Snapshot kumulatif Approved sesudah entry ini (diisi
            // Task 5 saat finalisasi approval); null selama Draft/
            // Submitted.
            $table->decimal('cumulative_volume', 18, 4)->nullable();
            $table->text('notes')->nullable();
            $table->string('status')->default('Draft');
            // Identitas klien untuk sinkronisasi offline (Task 6);
            // kolom lahir di task ini, unique global per brief
            // Task 2 (backstop DB untuk pemeriksaan service).
            $table->char('client_uuid', 36)->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('client_uuid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('progress_entries');
    }
};
