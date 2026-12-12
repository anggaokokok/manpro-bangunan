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
        // Timestamp ketat sesudah ...000058 (FK penutup stock_movements
        // Task 7, migrasi sequential terakhir); FK companies/branches/
        // projects/users yang semuanya lebih awal. Opname gudang murni
        // entitas stok (spec §6d), dengan lifecycle Draft ->
        // Finalized saja; penyesuaian saldo selalu lewat movement
        // adjustment StockService, tidak pernah tulis saldo langsung.
        Schema::create('stock_opnames', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik opname: dimensi pool stok yang dihitung
            // (divalidasi service); restrictOnDelete mengikuti pola
            // FK proyek dokumen pengadaan (...000056).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->date('opname_date');
            // `Draft`|`Finalized` (konstanta STATUS_* pada model).
            $table->string('status')->default('Draft');
            // Penfinalisasi opname (diisi saat finalize).
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('finalized_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // C-11: PG unique nullable tidak menegakkan "satu opname
            // OPEN per proyek" — penegakan manual di service di dalam
            // transaksi terkunci proyek. Index ini hanya mempercepat
            // pemeriksaan tersebut.
            $table->index(['project_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_opnames');
    }
};
