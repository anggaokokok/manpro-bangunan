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
        // Timestamp ketat sesudah safety_inspections (...000073, ruling
        // C-4: ...000074 Task 5 sebelum Task 6 dst.).
        //
        // Insiden K3 atas satu proyek: record posting (create lewat
        // ensureOpen incident_date). `incident_type`/`severity` TEKS
        // BEBAS wajib (spec tidak mengunci enum). TANPA kolom status —
        // selesai/tidaknya tindak lanjut diturunkan dari
        // follow_up_completed_at non-null.
        Schema::create('incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->date('incident_date');
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->string('incident_type');
            $table->string('severity');
            $table->text('description');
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
        Schema::dropIfExists('incidents');
    }
};
