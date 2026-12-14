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
        // Timestamp ketat sesudah quality_plans (...000069).
        // Hasil inspeksi adalah nilai yang DICATAT pemeriksa QC pada
        // QualityInspectionService::recordResult (bukan approval
        // chain); berita acara adalah DocumentAttachment bertipe
        // signed_minutes yang menempel pada inspeksi, bukan tabel
        // terpisah.
        Schema::create('quality_inspections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('rab_item_id')->constrained('rab_items')->restrictOnDelete();
            $table->foreignId('progress_entry_id')->nullable()->constrained('progress_entries')->restrictOnDelete();
            $table->string('inspection_type');
            $table->date('inspection_date');
            $table->string('status')->default('Draft');
            $table->string('result')->nullable();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('inspected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('inspected_at')->nullable();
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
        Schema::dropIfExists('quality_inspections');
    }
};
