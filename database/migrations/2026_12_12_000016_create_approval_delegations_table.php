<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delegasi dasar: delegate bertindak atas nama delegator selama
     * jendela valid_from..valid_to; tercatat on_behalf_of pada step.
     * Delegasi tidak melewati larangan self-approval maupun cek scope
     * di ApprovalService.
     */
    public function up(): void
    {
        Schema::create('approval_delegations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delegator_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('delegate_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('valid_from');
            $table->timestamp('valid_to');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'delegate_id', 'is_active']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('approval_delegations');
    }
};
