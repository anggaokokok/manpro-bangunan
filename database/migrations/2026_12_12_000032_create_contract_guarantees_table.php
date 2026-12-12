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
        // Timestamp ketat sesudah contracts (...000031) yang dirujuk FK-nya.
        Schema::create('contract_guarantees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
            $table->string('type');
            $table->decimal('amount', 18, 2);
            $table->string('currency_code');
            $table->string('issuer');
            $table->date('issued_date')->nullable();
            // Kedaluwarsa jaminan adalah data wajib; status Active/
            // ExpiringSoon/Expired murni terhitung dari tanggal ini
            // (notifikasi peringatan adalah Tahap 8).
            $table->date('expires_on');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contract_guarantees');
    }
};
