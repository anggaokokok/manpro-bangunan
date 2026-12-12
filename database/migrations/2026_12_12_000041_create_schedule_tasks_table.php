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
        // Timestamp ketat sesudah rab_revisions (...000039) dan
        // projects yang dirujuk FK-nya.
        Schema::create('schedule_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Tautan opsional ke revisi RAB jadwal ini; bila terisi
            // wajib revisi milik proyek yang sama (guard service).
            $table->foreignId('rab_revision_id')->nullable()->constrained('rab_revisions')->nullOnDelete();
            $table->string('code');
            $table->string('name');
            $table->text('description')->nullable();
            // Granularitas jadwal Tahap 2 adalah tanggal Y-m-d,
            // bukan datetime; duration_days inklusif dihitung
            // service (end - start + 1 hari kalender).
            $table->date('planned_start_date');
            $table->date('planned_end_date');
            $table->unsignedInteger('duration_days');
            $table->string('status')->default('Planned');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['project_id', 'code'], 'schedule_tasks_project_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_tasks');
    }
};
