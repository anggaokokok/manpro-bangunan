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
        Schema::create('document_number_templates', function (Blueprint $table): void {
            $table->id();
            // company_id null = template global (level terlemah pada resolusi
            // template; lihat DocumentNumberService). Dikosongkan hanya lewat
            // keputusan konfigurasi, bukan nullOnDelete.
            $table->foreignId('company_id')->nullable()->constrained();
            $table->foreignId('branch_id')->nullable()->constrained();
            $table->string('project_code')->nullable();
            $table->string('document_type');
            $table->string('template');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['document_type', 'is_default']);
            $table->index(['company_id', 'branch_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_number_templates');
    }
};
