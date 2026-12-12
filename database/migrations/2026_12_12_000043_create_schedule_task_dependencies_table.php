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
        // Timestamp ketat sesudah schedule_tasks (...000041) yang
        // dirujuk kedua FK task-nya.
        Schema::create('schedule_task_dependencies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Denormalisasi dari proyek kedua task (guard service
            // menolak pasangan lintas proyek sebelum tulis).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('predecessor_task_id')->constrained('schedule_tasks')->cascadeOnDelete();
            $table->foreignId('successor_task_id')->constrained('schedule_tasks')->cascadeOnDelete();
            // FS|SS|FF|SF (keempat tipe sejak Tahap 2); lag boleh
            // negatif, rentang tervalidasi service -999..999.
            $table->string('type');
            $table->integer('lag_days')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(
                ['predecessor_task_id', 'successor_task_id', 'type'],
                'schedule_task_dependencies_pair_type_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_task_dependencies');
    }
};
