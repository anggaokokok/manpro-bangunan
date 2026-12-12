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
        // Timestamp ketat sesudah daily_reports (...000062) yang
        // dirujuk FK header-nya; FK workers/subcontractors lebih awal.
        Schema::create('manpower_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Baris adalah milik header laporan harian: cascade
            // mengikuti pola baris purchase_request_lines.
            $table->foreignId('daily_report_id')->constrained('daily_reports')->cascadeOnDelete();
            // Tepat satu sumber terisi per baris (worker XOR
            // subcontractor, ditegakkan service): keduanya nullable
            // karena bentuk barisnya eksklusif.
            $table->foreignId('worker_id')->nullable()->constrained('workers')->restrictOnDelete();
            $table->foreignId('subcontractor_id')->nullable()->constrained('subcontractors')->restrictOnDelete();
            $table->unsignedInteger('headcount')->default(1);
            // Snapshot peran/kru bebas dari form (bukan FK).
            $table->string('trade')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('manpower_entries');
    }
};
