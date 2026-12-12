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
        // Timestamp ketat sesudah ...000054 (purchase_order_lines yang
        // dirujuk FK-nya); FK companies/branches/projects/materials/
        // rab_items/users lebih awal. Ledger append-only: tanpa
        // softDeletes dan tanpa kolom saldo — saldo qty dan nilai selalu
        // diturunkan dari movement oleh StockService (Task 6 Tahap 4).
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Pool valuasi adalah tripel (project_id, material_id,
            // currency_code) — keputusan File Structure: tidak ada entitas
            // gudang. company/branch movement mengikuti proyek pemilik.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            // Jejak alokasi pemakaian ke pekerjaan: nullable hanya jejak;
            // wajib pada movement keluar manual (divalidasi service).
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->nullOnDelete();
            // `in`|`out`|`adjustment` (konstanta TYPE_* pada model).
            $table->string('type');
            // Bertanda hanya untuk adjustment; in/out selalu > 0
            // (divalidasi StockService sebelum tulis).
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_cost', 18, 4);
            $table->string('currency_code');
            $table->date('movement_date');
            // FQCN entitas sumber (mis. GoodsReceipt/StockOpname) + id-nya;
            // bukan FK polimorfik karena sumbernya entitas internal.
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            // Baris PO asal penerimaan masuk (Task 7): restrictOnDelete
            // menjaga ledger historis tetap dapat ditelusur ke baris PO.
            $table->foreignId('purchase_order_line_id')->nullable()->constrained('purchase_order_lines')->restrictOnDelete();
            // SENGAJA tanpa constraint FK pada task ini: tabel
            // goods_receipt_lines lahir Task 7; FK penutup ditambah
            // migrasi Task 7 dengan timestamp sesudah tabel ini (C-3).
            $table->unsignedBigInteger('goods_receipt_line_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'material_id', 'currency_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
