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
        // Timestamp ketat sesudah ...000048 (migrasi sequential terakhir);
        // FK ke companies/branches/projects yang semuanya lebih awal.
        Schema::create('project_correspondences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik surat: restrictOnDelete mengikuti preseden
            // FK proyek transmittal (...000047) — riwayat agenda surat
            // milik proyek tidak boleh hilang bersama proyek yang
            // terhapus keras.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->string('direction');
            // Nomor surat: surat keluar dari DocumentNumberService tipe
            // `correspondence`; surat masuk nomor agenda eksternal manual.
            // Keduanya dijaga unik komposit di bawah.
            $table->string('number');
            $table->date('letter_date');
            $table->string('sender_name')->nullable();
            $table->string('recipient_name')->nullable();
            $table->string('subject');
            $table->string('status')->default('Registered');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'project_id', 'direction', 'number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_correspondences');
    }
};
