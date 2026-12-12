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
        Schema::create('ahsp_lines', function (Blueprint $table): void {
            $table->id();

            // AhspLine adalah entitas anak WorkItem: scope company/cabang
            // diwarisi dari induk (tanpa company_id/branch_id sendiri) dan
            // baris ikut terhapus fisik bersama induknya.
            $table->foreignId('work_item_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->decimal('coefficient', 12, 4);
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            // unit_price didenominasi currency_code milik WorkItem induk
            // (default IDR) — bukan kolom mata uang sendiri.
            $table->decimal('unit_price', 18, 2);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ahsp_lines');
    }
};
