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
        Schema::create('work_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code');
            $table->string('name');
            // WorkItem yang sudah memakai unit/kategori tidak boleh yatim
            // bila master acuannya dihapus fisik; arsip UI adalah soft-delete.
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->constrained('work_item_categories')->restrictOnDelete();
            $table->text('specification')->nullable();
            // Mata uang denominasi harga satuan AHSP template ini: baris
            // AhspLine tidak membawa kolom mata uang sendiri, ia memakai
            // currency_code milik WorkItem induk (default IDR). Nilai ini
            // adalah kode mata uang template master, bukan snapshot kurs
            // transaksi (snapshot berlaku saat Tahap 2 menyalin template
            // ke RabItem berversi).
            $table->string('currency_code')->default('IDR');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            // Unique kode per company bersifat permanen, termasuk baris
            // terarsip/soft-deleted (pola Task 9).
            $table->unique(['company_id', 'code'], 'work_items_company_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('work_items');
    }
};
