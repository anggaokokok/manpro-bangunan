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
        // Kolom awarded_bid_id sengaja ditambah pada migrasi terpisah
        // 000037 sesudah tender_bids ada (C-02: timestamp FK ketat
        // sesudah tabel yang dirujuk).
        Schema::create('tenders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code');
            $table->string('title');
            // Klien tender adalah master acuan wajib (pola projects):
            // tender tidak boleh yatim bila master acuannya dihapus fisik.
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->decimal('estimated_value', 18, 2)->nullable();
            $table->string('currency_code')->default('IDR');
            $table->date('submission_deadline')->nullable();
            $table->string('status')->default('Open');
            $table->timestamps();
            $table->softDeletes();

            // Unique kode tender per company bersifat permanen,
            // termasuk baris terarsip/soft-deleted (pola projects).
            $table->unique(['company_id', 'code'], 'tenders_company_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenders');
    }
};
