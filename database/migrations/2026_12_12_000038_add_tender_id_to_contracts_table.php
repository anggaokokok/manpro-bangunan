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
        // Timestamp ketat sesudah tenders (...000033) yang dirujuk
        // FK-nya. Kontrak lahir manual (Task 3) tidak punya tender:
        // tender_id nullable dan nullOnDelete.
        Schema::table('contracts', function (Blueprint $table): void {
            $table->foreignId('tender_id')
                ->nullable()
                ->after('project_id')
                ->constrained('tenders')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table): void {
            $table->dropForeign(['tender_id']);
            $table->dropColumn('tender_id');
        });
    }
};
