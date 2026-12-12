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
        Schema::create('materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code');
            $table->string('name');
            // Material yang sudah memakai unit/kategori tidak boleh yatim
            // bila master acuannya dihapus fisik; arsip UI adalah soft-delete.
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->constrained('material_categories')->restrictOnDelete();
            $table->text('specification')->nullable();
            $table->boolean('is_active')->default(true);
            // Klasifikasi kritis/non-kritis WAJIB eksplisit (spec §6a):
            // NOT NULL tanpa nilai default di lapisan mana pun — tidak ada
            // default diam-diam yang membuat material baru lolos gate.
            $table->boolean('is_critical');
            $table->timestamps();
            $table->softDeletes();

            // Unique kode per company bersifat permanen, termasuk baris
            // terarsip/soft-deleted (pola Task 9).
            $table->unique(['company_id', 'code'], 'materials_company_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('materials');
    }
};
