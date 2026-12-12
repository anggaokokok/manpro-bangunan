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
        // Migrasi penutup (ruling K1): FK
        // progress_entries.opname_period_id ke opname_periods.id.
        // Timestamp ketat sesudah opname_periods (...000066) yang
        // dirujuk dan sesudah progress_entries (...000065) pemilik
        // kolom. Kolomnya sudah ada sebagai unsignedBigInteger
        // nullable sejak Task 2, sengaja tanpa FK constraint
        // karena tabel induk belum lahir saat itu.
        // restrictOnDelete mengikuti FK penutup ...000058:
        // riwayat progres yang sudah berkelompok tidak boleh
        // kehilangan kelompoknya lewat hapus keras header.
        Schema::table('progress_entries', function (Blueprint $table): void {
            $table->foreign('opname_period_id')
                ->references('id')
                ->on('opname_periods')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('progress_entries', function (Blueprint $table): void {
            $table->dropForeign(['opname_period_id']);
        });
    }
};
