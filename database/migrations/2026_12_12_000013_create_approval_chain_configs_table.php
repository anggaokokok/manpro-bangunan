<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rantai persetujuan terkonfigurasi per company x cabang x subjek.
     *
     * branch_key adalah kolom bantu unique (pola Task 6): branch null
     * (level company) dinormalisasi hook model menjadi sentinel 'ALL',
     * id menjadi string id — karena PostgreSQL menganggap NULL berbeda
     * pada unique biasa.
     */
    public function up(): void
    {
        Schema::create('approval_chain_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('branch_key');
            $table->string('subject_key');
            $table->json('steps');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(
                ['company_id', 'branch_key', 'subject_key'],
                'approval_chain_configs_scope_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('approval_chain_configs');
    }
};
