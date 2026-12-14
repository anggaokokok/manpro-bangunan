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
        // Timestamp ketat sesudah lab_tests (...000071): FK ke
        // quality_inspections (...000070) dan lab_tests (...000071)
        // baru lahir sesudah kedua tabel itu (ruling C-4).
        //
        // NCR dicatat MANUAL oleh QC (spec §6f/§9.5 "dicatat", bukan
        // dibuat otomatis dari hasil Rejected/Fail). Tautan sumber
        // inspeksi/lab OPSIONAL dan tervalidasi bila diisi. Nomor
        // `ncr` dialokasikan DocumentNumberService P-12 pada create.
        Schema::create('non_conformances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->string('number')->unique();
            $table->foreignId('rab_item_id')->constrained('rab_items')->restrictOnDelete();
            $table->foreignId('progress_entry_id')->nullable()->constrained('progress_entries')->restrictOnDelete();
            $table->foreignId('quality_inspection_id')->nullable()->constrained('quality_inspections')->restrictOnDelete();
            $table->foreignId('lab_test_id')->nullable()->constrained('lab_tests')->restrictOnDelete();
            $table->date('reported_date');
            $table->text('description');
            $table->text('corrective_action')->nullable();
            $table->string('status')->default('Open');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->date('closed_date')->nullable();
            $table->text('closure_notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('non_conformances');
    }
};
