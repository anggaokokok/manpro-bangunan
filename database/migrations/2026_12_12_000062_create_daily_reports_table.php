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
        // Timestamp ketat sesudah ...000061 (payables); header harus
        // lebih awal dari baris anak manpower/equipment_entries yang
        // mereferensikan FK-nya (Task 1 Tahap 5, ruling K20).
        Schema::create('daily_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik laporan: restrictOnDelete mengikuti preseden
            // FK proyek dokumen — riwayat lapangan milik proyek tidak
            // boleh hilang bersama proyek yang terhapus keras.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->date('report_date');
            $table->string('status')->default('Draft');
            // Pelapor = aktor create lewat DailyReportService.
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->string('weather')->nullable();
            $table->text('work_summary')->nullable();
            $table->text('obstacles')->nullable();
            $table->text('instructions')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('locked_at')->nullable();
            // Identitas klien untuk sinkronisasi offline (Task 6);
            // kolom lahir di Task 1. Unique komposit
            // (company_id, client_uuid) per ruling K4: UUID yang sama
            // antar-company bukan tabrakan identitas; beberapa NULL
            // (laporan manual) tetap diizinkan unique.
            $table->char('client_uuid', 36)->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Satu laporan per proyek per hari kalender (backstop DB
            // untuk pemeriksaan service DAILY_REPORT_DUPLICATE_DATE).
            $table->unique(['project_id', 'report_date']);
            $table->unique(['company_id', 'client_uuid']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_reports');
    }
};
