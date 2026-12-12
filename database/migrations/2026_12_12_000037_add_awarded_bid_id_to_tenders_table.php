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
        // Timestamp ketat sesudah tender_bids (...000035) yang dirujuk
        // FK awarded_bid_id (C-02): kolom penunjuk pemenang tidak
        // dibuat di migrasi create tenders.
        Schema::table('tenders', function (Blueprint $table): void {
            $table->foreignId('awarded_bid_id')
                ->nullable()
                ->after('status')
                ->constrained('tender_bids')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenders', function (Blueprint $table): void {
            $table->dropForeign(['awarded_bid_id']);
            $table->dropColumn('awarded_bid_id');
        });
    }
};
