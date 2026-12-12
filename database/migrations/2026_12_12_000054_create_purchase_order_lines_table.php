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
        // Timestamp ketat sesudah purchase_orders (...000053) yang
        // dirujuk FK header-nya; FK materials/rab_items/
        // purchase_request_lines/units lebih awal.
        Schema::create('purchase_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Baris adalah milik header PO: cascade mengikuti pola
            // baris MRQ (...000051).
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            // Material master existing untuk PO material (wajib null
            // untuk PO subkon, Task 5): restrictOnDelete mengikuti
            // pola baris MRQ — baris PO resmi tidak boleh hilang
            // materialnya dari bawah.
            $table->foreignId('material_id')->nullable()->constrained('materials')->restrictOnDelete();
            // Rujukan opsional ke item RAB proyek yang sama;
            // nullOnDelete karena rujukan ini penunjuk sumber
            // kebutuhan, bukan identitas baris.
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->nullOnDelete();
            // Rujukan opsional ke baris MRQ Submitted (hanya PO
            // material): restrictOnDelete — kuantitas yang sudah
            // dipesan membaca baris MRQ asalnya.
            $table->foreignId('purchase_request_line_id')->nullable()->constrained('purchase_request_lines')->restrictOnDelete();
            // Snapshot satuan (material.unit_id untuk material;
            // rab_item.unit_id untuk subkon, Task 5): restrictOnDelete
            // mengikuti material.
            $table->foreignId('unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_price', 18, 2);
            // Progres penerimaan material (Task 7) dan sertifikasi
            // subkon (Task 9) mulai dari nol.
            $table->decimal('received_quantity', 18, 4)->default('0.0000');
            $table->decimal('certified_quantity', 18, 4)->default('0.0000');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_order_lines');
    }
};
