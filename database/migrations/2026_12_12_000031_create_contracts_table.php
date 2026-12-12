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
        Schema::create('contracts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // FK kanonis tunggal kontrak -> proyek (C-02: timestamp ketat
            // sesudah projects ...000028). Satu proyek satu kontrak utama:
            // project_id UNIQUE; tidak ada projects.contract_id.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Nomor dokumen dari DocumentNumberService (unik global).
            $table->string('number')->unique();
            // Nilai kontrak ASAL: tidak pernah ditulis ulang oleh VO
            // (Task 12 membaca nilai ini; currentValue() menurunkan nilai
            // kini dari value + amendment Approved).
            $table->decimal('value', 18, 2);
            $table->string('currency_code');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('retention_percent', 5, 2)->default(0);
            // Jadwal pelepasan retensi per kontrak: list item
            // {"stage": string, "percent": string, "conditions": list<string>}.
            $table->json('retention_release_schedule')->nullable();
            // Syarat termin sebagai DATA kontrak pada tahap ini; entitas
            // invoice/termin lahir pada Tahap 7.
            $table->unsignedInteger('payment_term_days')->nullable();
            $table->text('payment_term_description')->nullable();
            $table->string('status')->default('Draft');
            $table->timestamps();
            $table->softDeletes();

            $table->unique('project_id', 'contracts_project_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contracts');
    }
};
