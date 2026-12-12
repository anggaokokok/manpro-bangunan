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
        // Timestamp ketat sesudah tenders (...000033) dan
        // tender_participants (...000034) yang dirujuk FK-nya.
        Schema::create('tender_bids', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Denormalisasi dari peserta, dipakai pemeriksaan
            // lintas-company saat award (bid.tender_id wajib sama
            // dengan tender yang di-award).
            $table->foreignId('tender_id')->constrained('tenders')->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained('tender_participants')->cascadeOnDelete();
            $table->decimal('amount', 18, 2);
            $table->string('currency_code')->default('IDR');
            $table->date('submitted_at');
            $table->text('notes')->nullable();
            $table->boolean('is_winner')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tender_bids');
    }
};
