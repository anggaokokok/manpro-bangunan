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
        // Timestamp ketat sesudah schedule_tasks (...000041) dan
        // projects yang dirujuk FK-nya.
        Schema::create('schedule_milestones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Penanda tanggal opsional pada satu task; milestone
            // bukan node CPM dan tidak memiliki durasi.
            $table->foreignId('schedule_task_id')->nullable()->constrained('schedule_tasks')->nullOnDelete();
            $table->string('code');
            $table->string('name');
            $table->date('planned_date');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['project_id', 'code'], 'schedule_milestones_project_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_milestones');
    }
};
