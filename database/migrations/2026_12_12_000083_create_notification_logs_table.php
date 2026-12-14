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
        // Timestamp ketat sesudah tabel induk (companies/branches/users
        // pada migrasi fondasi awal) yang dirujuk FK-nya.
        Schema::create('notification_logs', function (Blueprint $table): void {
            $table->id();
            // company_id wajib: setiap baris log selalu milik satu
            // company dari subjek/payload pemicunya (dispatcher Task 5).
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel');
            $table->string('type');
            // Morph nullable: pengiriman manual/dummy tanpa subjek sah
            // tidak memaksa subjek fiktif.
            $table->nullableMorphs('subject');
            // Email atau nomor telepon apa adanya sesuai kanal.
            $table->string('recipient');
            // Konteks peristiwa bebas; jaminan menyimpan expires_on
            // sebagai kunci episode dedup scan.
            $table->json('payload')->nullable();
            $table->string('status');
            // Maks 255 char (varchar default) — dispatcher memotong.
            $table->string('error_message')->nullable();
            // Null = sistem/scan (tanpa aktor manusia).
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'type']);
            $table->index(['company_id', 'channel']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
    }
};
