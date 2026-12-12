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
        Schema::create('document_number_sequences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('branch_key');
            $table->string('project_key');
            $table->string('document_type');
            $table->unsignedInteger('year');
            $table->unsignedInteger('current_value')->default(0);
            $table->timestamps();

            $table->unique(
                ['company_id', 'branch_key', 'project_key', 'document_type', 'year'],
                'document_number_sequences_bucket_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_number_sequences');
    }
};
