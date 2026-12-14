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
        // Timestamp ketat sesudah quality_inspections (...000070);
        // sequential Task 1 < Task 2 < Task 3 (FK NCR ke lab lahir
        // sesudah tabel ini — C-4).
        //
        // Hasil uji (Pass/Fail) adalah nilai yang DICATAT aktor lab/QC
        // pada LabTestService::recordResult, bukan ambang otomatis:
        // flag biner RabItem.requires_lab_test hanya dibaca gate Task 4.
        // Hasil lab sebagai bukti gate adalah DocumentAttachment bertipe
        // lab_result yang menempel pada LabTest via jalur attachment
        // kanonis (bukan tabel terpisah, bukan sertifikat material
        // `material_certificate` Tahap 4). `external_certificate_number`
        // adalah nomor lab eksternal teks bebas — BUKAN nomor sistem.
        Schema::create('lab_tests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('rab_item_id')->constrained('rab_items')->restrictOnDelete();
            $table->foreignId('progress_entry_id')->nullable()->constrained('progress_entries')->restrictOnDelete();
            $table->string('test_type');
            $table->date('sample_date');
            $table->date('test_date')->nullable();
            $table->string('status')->default('Draft');
            $table->string('result_status')->nullable();
            $table->decimal('result_value', 18, 4)->nullable();
            $table->string('result_unit')->nullable();
            $table->foreignId('tested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('tested_at')->nullable();
            $table->string('external_certificate_number')->nullable();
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
        Schema::dropIfExists('lab_tests');
    }
};
