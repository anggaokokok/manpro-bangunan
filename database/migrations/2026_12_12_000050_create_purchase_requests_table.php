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
        // Timestamp ketat sesudah ...000049 (migrasi sequential terakhir);
        // FK ke companies/branches/projects/users yang semuanya lebih awal.
        Schema::create('purchase_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik MRQ: restrictOnDelete mengikuti preseden
            // FK proyek dokumen (...000047) — riwayat pengadaan milik
            // proyek tidak boleh hilang bersama proyek yang terhapus keras.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Nomor dari DocumentNumberService tipe `purchase_request`
            // (unik; format nomor sendiri sudah memuat kode company/
            // cabang/proyek, sehingga unik di kolom ini adalah unik
            // per company sekaligus per bucket penomoran).
            $table->string('number')->unique();
            $table->string('status')->default('Draft');
            // Pemohon = aktor yang membuat MRQ lewat service.
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('submitted_at')->nullable();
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
        Schema::dropIfExists('purchase_requests');
    }
};
