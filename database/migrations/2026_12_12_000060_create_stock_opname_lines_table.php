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
        // Timestamp ketat sesudah stock_opnames (...000059) yang
        // dirujuk FK header-nya; FK materials/rab_items lebih awal.
        Schema::create('stock_opname_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Baris adalah milik header opname: cascade mengikuti pola
            // baris dokumen pengadaan (...000057).
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            // Material yang dihitung; restrictOnDelete menjaga jejak
            // hitung fisik historis dari material asalnya.
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            // Sub-pool alokasi pekerjaan (nullable = pool proyek umum);
            // nullOnDelete mengikuti pola jejak rab_item ledger.
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->nullOnDelete();
            // Pool valuasi yang dihitung baris ini (tripel proyek x
            // material x mata uang, pola ledger Task 6).
            $table->string('currency_code');
            // Hasil hitung fisik (>= 0, divalidasi service).
            $table->decimal('counted_quantity', 18, 4);
            // Snapshot saldo sistem pool: diisi saat baris ditulis dan
            // diperbarui saat finalize dari saldo ledger terkini
            // sebelum delta dihitung (divalidasi service).
            $table->decimal('system_quantity', 18, 4);
            $table->timestamps();
            $table->softDeletes();

            // Satu baris hitung per pool per opname. Baris ber-rab_item
            // null tidak ditegakkan unique ini di PostgreSQL (NULL
            // distinct) — pemeriksaan duplikat manual di service
            // adalah penegak utamanya (C-11).
            $table->unique(['stock_opname_id', 'material_id', 'rab_item_id', 'currency_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_opname_lines');
    }
};
