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
        // Timestamp ketat sesudah purchase_request_lines (...000051)
        // yang dirujuk FK opsionalnya; FK materials/rab_items/users
        // lebih awal.
        Schema::create('material_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik submittal: restrictOnDelete mengikuti pola
            // FK proyek dokumen pengadaan (...000050) — riwayat
            // submittal milik proyek tidak boleh hilang bersama proyek
            // yang terhapus keras.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Material master yang disubmittal: restrictOnDelete
            // mengikuti pola baris MRQ — material yang sudah tersubmittal
            // resmi tidak boleh hilang dari bawahnya.
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            // Spesifisitas gate opsional (Task 2): submittal ber-rab_item
            // hanya menaungi panggilan ber-rab yang sama; null = umum
            // per material+proyek. nullOnDelete karena rujukan ini
            // penunjuk spesifisitas, bukan identitas submittal.
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->nullOnDelete();
            // Spesifisitas yang sama ke satu baris kebutuhan MRQ.
            $table->foreignId('purchase_request_line_id')->nullable()->constrained('purchase_request_lines')->nullOnDelete();
            $table->string('status')->default('Draft');
            // Finalisasi approval lewat handler (pola rab_revisions).
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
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
        Schema::dropIfExists('material_approvals');
    }
};
