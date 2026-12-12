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
        Schema::create('document_numbers', function (Blueprint $table): void {
            $table->id();
            $table->string('number')->unique();
            $table->foreignId('sequence_id')->constrained('document_number_sequences')->restrictOnDelete();
            $table->foreignId('company_id')->constrained();
            $table->string('branch_key');
            $table->string('project_key');
            $table->string('document_type');
            $table->unsignedInteger('year');
            $table->unsignedInteger('sequence');
            $table->timestamp('issued_at');
            $table->timestamps();

            $table->index(['company_id', 'document_type', 'year']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_numbers');
    }
};
