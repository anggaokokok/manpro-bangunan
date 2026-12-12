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
        Schema::create('project_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // project_id sengaja polos tanpa FK: entitas Project Tahap 2
            // menambahkan FK lewat migrasi baru (lihat Interfaces Task 6).
            $table->unsignedBigInteger('project_id')->nullable();
            // Kolom bantu unique: PostgreSQL menganggap NULL berbeda pada
            // unique biasa, jadi branch/project null dinormalisasi model
            // menjadi sentinel 'ALL' (Task 6 memakai (string) id, berbeda
            // dari sentinel kode HQ/PRJ milik Task 5).
            $table->string('branch_key');
            $table->string('project_key');
            $table->unsignedInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('status')->default('Open');
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['company_id', 'branch_key', 'project_key', 'year', 'month'],
                'project_periods_scope_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_periods');
    }
};
