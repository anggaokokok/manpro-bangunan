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
        // Timestamp ketat sesudah ...000046 (migrasi sequential terakhir);
        // FK ke companies/branches/projects/users yang semuanya lebih awal.
        Schema::create('document_transmittals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik transmittal: restrictOnDelete mengikuti
            // preseden FK proyek kontrak (...000031) — riwayat pengiriman
            // dokumen milik proyek tidak boleh hilang bersama proyek yang
            // terhapus keras.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Nomor dari DocumentNumberService tipe `transmittal` (unik;
            // format nomor sendiri sudah memuat kode company/cabang/
            // proyek, sehingga unik di kolom ini adalah unik per company
            // sekaligus per bucket penomoran — ruling C-16).
            $table->string('number')->unique();
            $table->string('sender_name');
            $table->string('recipient_name');
            $table->text('notes')->nullable();
            $table->string('status')->default('Draft');
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_transmittals');
    }
};
