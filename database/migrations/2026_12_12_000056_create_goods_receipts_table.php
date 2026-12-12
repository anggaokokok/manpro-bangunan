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
        // Timestamp ketat sesudah ...000055 (stock_movements Task 6,
        // migrasi sequential terakhir); FK ke companies/branches/
        // projects/purchase_orders/users yang semuanya lebih awal.
        Schema::create('goods_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik penerimaan: denormalisasi dari PO
            // (divalidasi service); restrictOnDelete mengikuti pola
            // FK proyek dokumen pengadaan (...000050).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Satu-satunya sumber penerimaan material adalah PO
            // material Issued (divalidasi service); restrictOnDelete
            // menjaga stok masuk historis tetap dapat ditelusur ke PO.
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            // Nomor dokumen dari DocumentNumberService tipe
            // `goods_receipt`, terisi hanya saat Confirmed; nullable
            // unik selama Draft.
            $table->string('number')->nullable()->unique();
            $table->string('status')->default('Draft');
            $table->date('received_date');
            // Nomor surat jalan eksternal supplier (teks bebas dokumen
            // sumber); berkas surat jalan adalah DocumentAttachment
            // bertipe `delivery_note` terikat penerimaan ini.
            $table->string('delivery_note_no')->nullable();
            // Pengonfirmasi penerimaan (diisi saat confirm).
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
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
        Schema::dropIfExists('goods_receipts');
    }
};
