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
        // Timestamp ketat sesudah purchase_requests (...000050) yang
        // dirujuk FK header-nya; FK materials/rab_items/units lebih awal.
        Schema::create('purchase_request_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Baris adalah milik header MRQ: cascade mengikuti pola
            // baris transmittal (...000048).
            $table->foreignId('purchase_request_id')->constrained('purchase_requests')->cascadeOnDelete();
            // Material master existing (bukan salinan): restrictOnDelete
            // mengikuti pola baris transmittal — material yang sudah
            // masuk MRQ resmi tidak boleh hilang dari bawahnya.
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            // Rujukan opsional ke item RAB proyek yang sama; nullOnDelete
            // karena rujukan ini penunjuk kebutuhan, bukan identitas baris.
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->nullOnDelete();
            // Snapshot satuan dari Material.unit_id saat baris dibuat
            // (bukan input bebas): restrictOnDelete mengikuti material.
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->date('required_date')->nullable();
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
        Schema::dropIfExists('purchase_request_lines');
    }
};
