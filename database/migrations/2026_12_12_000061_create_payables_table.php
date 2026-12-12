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
        // Timestamp ketat sesudah ...000060 (stock_opname_lines
        // Task 8, migrasi procurement sequential terakhir); FK ke
        // companies/branches/projects/purchase_orders/
        // purchase_order_lines/goods_receipt_lines/suppliers/
        // subcontractors/rab_items yang semuanya lebih awal.
        // Hutang (payable) timbul dari penerimaan supplier yang
        // Confirmed (di dalam transaksi confirm Task 7) dan dari
        // sertifikasi jasa subkontraktor (PayableService Task 9) —
        // titik hutang adalah momen kontraktual itu, bukan
        // pembayaran kas (Tahap 7). Sengaja TANPA softDeletes dan
        // tanpa kolom nominal tersimpan: nominal adalah turunan
        // `quantity x unit_price` (computedAmount), status lahir
        // hanya `Open` pada tahap ini.
        Schema::create('payables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik hutang: denormalisasi dari PO
            // (divalidasi service); restrictOnDelete mengikuti pola
            // FK proyek dokumen pengadaan (...000056).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // PO asal hutang: restrictOnDelete menjaga jejak hutang
            // tetap dapat ditelusur ke PO-nya.
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines')->restrictOnDelete();
            // Baris penerimaan asal (wajib terisi untuk hutang
            // supplier; null untuk hutang sertifikasi subkon).
            $table->foreignId('goods_receipt_line_id')->nullable()->constrained('goods_receipt_lines')->restrictOnDelete();
            // Snapshot pihak PO: tepat satu terisi mengikuti type
            // PO (supplier untuk PO material, subcontractor untuk
            // PO subkon); nullOnDelete mengikuti pola pihak PO
            // (...000053) karena rujukan hutang ke pihak bukan
            // identitas baris.
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('subcontractor_id')->nullable()->constrained('subcontractors')->nullOnDelete();
            // Snapshot RabItem baris PO (null bila baris PO tanpa
            // alokasi RAB).
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->nullOnDelete();
            // Kuantitas yang berhutang pada peristiwa ini (qty
            // diterima per baris penerimaan, atau qty tersertifikasi
            // per sertifikasi subkon); harga satuan selalu harga
            // baris PO saat peristiwa terjadi.
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_price', 18, 2);
            $table->string('currency_code');
            // Tanggal timbul hutang: received_date penerimaan untuk
            // hutang supplier, tanggal sertifikasi untuk subkon.
            $table->date('payable_date');
            // `Open` saja pada tahap ini (konstanta STATUS_OPEN);
            // transisi Paid/pembayaran parsial adalah Tahap 7 dan
            // tidak dimodelkan kolomnya sekarang.
            $table->string('status')->default('Open');
            $table->text('notes')->nullable();
            $table->timestamps();

            // Pemeriksaan keberadaan hutang pada cancel PO
            // (PurchaseOrderService) dan agregasi outstanding per
            // proyek+status (PayableService) dipercepat index ini.
            $table->index('purchase_order_id');
            $table->index(['project_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payables');
    }
};
