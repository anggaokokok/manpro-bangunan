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
        // Timestamp ketat sesudah non_conformances (...000072, ruling
        // C-4: ...000073 Task 5 sebelum Task 6 dst.).
        //
        // Inspeksi K3 berkala atas satu proyek: record posting
        // (create lewat ensureOpen inspection_date). TANPA kolom
        // status — selesai/tidaknya tindak lanjut diturunkan dari
        // follow_up_completed_at non-null.
        Schema::create('safety_inspections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->date('inspection_date');
            $table->foreignId('inspected_by')->constrained('users')->restrictOnDelete();
            $table->string('location')->nullable();
            $table->text('findings')->nullable();
            $table->text('follow_up_notes')->nullable();
            $table->dateTime('follow_up_completed_at')->nullable();
            $table->foreignId('follow_up_completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('safety_inspections');
    }
};
