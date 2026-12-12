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
        // Timestamp ketat sesudah schedule_task_rab_allocations (...000044),
        // rab_revisions (...000039), dan projects yang dirujuk FK-nya.
        Schema::create('schedule_curve_points', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Denormalisasi dari proyek revisi (snapshot milik revisi).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('rab_revision_id')->constrained('rab_revisions')->cascadeOnDelete();
            $table->date('curve_date');
            // Kontribusi bobot pada tanggal ini dan kumulatifnya untuk
            // revisi itu; skala 6dp (distribusi linear harian Task 10).
            $table->decimal('daily_weight_percent', 12, 6);
            $table->decimal('cumulative_weight_percent', 12, 6);
            $table->timestamps();

            $table->unique(
                ['rab_revision_id', 'curve_date'],
                'schedule_curve_points_revision_date_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_curve_points');
    }
};
