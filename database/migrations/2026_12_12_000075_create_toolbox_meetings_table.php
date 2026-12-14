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
        // Timestamp ketat sesudah incidents (...000074, ruling C-4:
        // ...000075 Task 6 sesudah Task 5).
        //
        // Toolbox meeting berkala atas satu proyek: record fakta
        // selesai saat dibuat (create lewat ensureOpen
        // meeting_date; TANPA status/lifecycle). Cek APD adalah
        // `ppe_check_notes` pada pertemuan ini; daftar hadir
        // naratif (`attendees_notes`) — tanpa entitas APD, entitas
        // daftar hadir, atau relasi ke Attendance/Worker.
        Schema::create('toolbox_meetings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->date('meeting_date');
            $table->foreignId('led_by')->constrained('users')->restrictOnDelete();
            $table->string('topic');
            $table->text('notes')->nullable();
            $table->text('ppe_check_notes')->nullable();
            $table->text('attendees_notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('toolbox_meetings');
    }
};
