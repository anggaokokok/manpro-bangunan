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
        // Timestamp ketat sesudah manpower_entries (...000063);
        // FK header daily_reports lebih awal.
        Schema::create('equipment_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Baris adalah milik header laporan harian: cascade
            // mengikuti pola baris purchase_request_lines.
            $table->foreignId('daily_report_id')->constrained('daily_reports')->cascadeOnDelete();
            // Equipment master existing (bukan salinan): restrictOnDelete
            // mengikuti pola baris MRQ — equipment yang sudah masuk
            // laporan resmi tidak boleh hilang dari bawahnya.
            $table->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            // Jam operasi harian, skala 2 (bcmath di service).
            $table->decimal('operating_hours', 8, 2);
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
        Schema::dropIfExists('equipment_entries');
    }
};
