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
        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            // company_id null = rate global (fallback semua company, lihat
            // CurrencyService); rate company hanya dipakai company itu.
            $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('from_currency');
            $table->string('to_currency');
            $table->decimal('rate', 18, 6);
            $table->timestamp('effective_at');
            $table->timestamps();

            $table->index(
                ['company_id', 'from_currency', 'to_currency', 'effective_at'],
                'exchange_rates_pair_effective_index'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
