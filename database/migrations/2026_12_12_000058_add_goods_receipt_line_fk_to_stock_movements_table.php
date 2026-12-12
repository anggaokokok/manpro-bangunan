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
        // Migrasi penutup C-3: FK stock_movements.goods_receipt_line_id
        // ke goods_receipt_lines.id. Timestamp ketat sesudah
        // goods_receipt_lines (...000057) yang dirujuk dan sesudah
        // stock_movements (...000055) pemilik kolom. Kolomnya sudah
        // ada sebagai unsignedBigInteger nullable sejak Task 6;
        // restrictOnDelete mengikuti FK purchase_order_line_id pada
        // tabel yang sama (ledger historis tetap dapat ditelusur).
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreign('goods_receipt_line_id')
                ->references('id')
                ->on('goods_receipt_lines')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropForeign(['goods_receipt_line_id']);
        });
    }
};
