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
        // Timestamp ketat sesudah invoices (...000079). Baris
        // termin per RabItem: snapshot kumulatif saat termin dibuat
        // (volume kumulatif Approved s.d. period_end opname pemicu,
        // gross termin mengikat sebelumnya, gross termin ini,
        // retensi, dan net) — tidak pernah dihitung ulang sesudah
        // baris lahir. Tanpa SoftDeletes: snapshot baris termin
        // yang immutable (arsip dokumen memakai header).
        Schema::create('invoice_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('rab_item_id')->constrained('rab_items')->restrictOnDelete();
            $table->decimal('cumulative_volume', 18, 4);
            $table->decimal('unit_price', 18, 2);
            $table->decimal('cumulative_amount', 18, 2);
            $table->decimal('prior_gross_amount', 18, 2);
            $table->decimal('gross_amount', 18, 2);
            $table->decimal('retention_amount', 18, 2);
            $table->decimal('net_amount', 18, 2);
            $table->timestamps();

            $table->index(['invoice_id', 'rab_item_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
    }
};
