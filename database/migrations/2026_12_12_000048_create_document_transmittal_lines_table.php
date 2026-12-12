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
        // Timestamp ketat sesudah document_transmittals (...000047)
        // yang dirujuk FK header-nya.
        Schema::create('document_transmittal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('document_transmittal_id')->constrained('document_transmittals')->cascadeOnDelete();
            // Baris adalah REFERENSI ke attachment existing, bukan
            // salinan berkas. restrictOnDelete (ruling C-16): attachment
            // yang sudah masuk line resmi tidak boleh hilang dari bawah
            // transmittal yang pernah dikirim.
            $table->foreignId('document_attachment_id')->constrained('document_attachments')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Attachment yang sama tidak dapat dikirim dua kali dalam
            // satu transmittal. Penghapusan baris dari draft memakai
            // forceDelete di service (ruling C-14) agar pasangan ini
            // bebas ditambahkan ulang.
            $table->unique(
                ['document_transmittal_id', 'document_attachment_id'],
                'document_transmittal_lines_transmittal_attachment_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_transmittal_lines');
    }
};
