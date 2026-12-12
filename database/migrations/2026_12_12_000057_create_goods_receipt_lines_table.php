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
        // Timestamp ketat sesudah goods_receipts (...000056) yang
        // dirujuk FK header-nya; FK purchase_order_lines lebih awal.
        Schema::create('goods_receipt_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Baris adalah milik header penerimaan: cascade mengikuti
            // pola baris PO (...000054).
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->cascadeOnDelete();
            // Baris PO asal penerimaan: restrictOnDelete mengikuti
            // pola jejak ledger — kuantitas yang sudah diterima
            // membaca baris PO asalnya. Tanpa snapshot harga/material:
            // harga, material, RabItem, dan currency selalu dibaca
            // dari baris PO (satu sumber kebenaran).
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->restrictOnDelete();
            // Qty diterima pada penerimaan ini (> 0, divalidasi service).
            $table->decimal('quantity', 18, 4);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_lines');
    }
};
