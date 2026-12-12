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
        // Timestamp ketat sesudah schedule_tasks (...000041),
        // rab_items (...000040), dan projects yang dirujuk FK-nya.
        Schema::create('schedule_task_rab_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Denormalisasi dari proyek task/item (guard service
            // menolak pasangan lintas proyek/revisi sebelum tulis).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('schedule_task_id')->constrained('schedule_tasks')->cascadeOnDelete();
            $table->foreignId('rab_item_id')->constrained('rab_items')->cascadeOnDelete();
            // Porsi bobot item (persen dari total revisi) yang
            // dialokasikan ke task ini; > 0 ditegakkan service.
            $table->decimal('allocated_weight_percent', 8, 4);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(
                ['schedule_task_id', 'rab_item_id'],
                'schedule_task_rab_allocations_task_item_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_task_rab_allocations');
    }
};
