<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Kolom project_id pada project_periods dibuat polos tanpa FK di
     * Tahap 1; FK ini ditambah sesudah tabel projects ada (urutan nama
     * file menentukan urutan jalan migrasi). project_id tetap nullable:
     * periode level company (project null) tetap valid.
     */
    public function up(): void
    {
        Schema::table('project_periods', function (Blueprint $table): void {
            $table->foreign('project_id')
                ->references('id')
                ->on('projects')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('project_periods', function (Blueprint $table): void {
            $table->dropForeign(['project_id']);
        });
    }
};
