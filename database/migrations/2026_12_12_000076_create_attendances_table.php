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
        // Timestamp ketat sesudah toolbox_meetings (...000075, ruling
        // C-4: ...000076 Task 7 sesudah Task 6).
        //
        // Attendance per orang per hari adalah entitas TERPISAH PENUH
        // dari ManpowerEntry (ruling C-6): tidak ada derivasi otomatis
        // dan tidak ada pembacaan manpower untuk mengisinya (atau
        // sebaliknya) — manpower tetap menghitung yang hadir di
        // laporan harian, sedangkan attendance mencatat status per
        // orang termasuk Absent yang tidak terwakili manpower.
        // `daily_report_id` nullable opsional murni penelusuran
        // (hanya boleh tertaut bila proyek dan tanggal cocok,
        // ditegakkan AttendanceService).
        //
        // Unique DB komposit adalah BACKSTOP; otoritas anti-duplikat
        // adalah AttendanceService (ruling C-5). Di PostgreSQL,
        // baris worker (subcontractor_id NULL) dan baris subkon
        // (worker_id NULL) tidak saling menabrak dua unique ini.
        // Edge sadar: baris ter-soft-delete tetap menempati unique
        // DB, sehingga recreate setelah arsip akan menabrak backstop
        // — tidak ada jalur soft-delete attendance di plan.
        Schema::create('attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('daily_report_id')->nullable()->constrained('daily_reports')->nullOnDelete();
            $table->foreignId('worker_id')->nullable()->constrained('workers')->restrictOnDelete();
            $table->foreignId('subcontractor_id')->nullable()->constrained('subcontractors')->restrictOnDelete();
            $table->unsignedInteger('headcount')->default(1);
            $table->string('trade')->nullable();
            $table->date('work_date');
            $table->string('status');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['project_id', 'worker_id', 'work_date']);
            $table->unique(['project_id', 'subcontractor_id', 'work_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendances');
    }
};
