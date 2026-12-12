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
        // Timestamp ketat sesudah rab_revisions (...000039), projects,
        // work_items, dan units yang dirujuk FK-nya.
        Schema::create('rab_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Denormalisasi dari revisi induk (project_id selalu sama
            // dengan rab_revisions.project_id revisi induknya).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('rab_revision_id')->constrained('rab_revisions')->cascadeOnDelete();
            // Referensi template AHSP; nilai yang berlaku adalah
            // salinannya di baris ini, bukan nilai template terkini.
            $table->foreignId('work_item_id')->nullable()->constrained('work_items')->nullOnDelete();
            $table->string('code');
            $table->string('name');
            $table->text('specification')->nullable();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('volume', 18, 4);
            $table->decimal('unit_price', 18, 2);
            $table->string('currency_code');
            // Bobot tersimpan hasil hitung RabRevisionService saja
            // (tidak ada kolom nominal tersimpan: amount selalu
            // diturunkan volume x harga satuan).
            $table->decimal('weight_percent', 8, 4)->default(0);
            $table->boolean('requires_shop_drawing')->default(false);
            $table->boolean('requires_lab_test')->default(false);
            $table->boolean('requires_qc_inspection')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['rab_revision_id', 'code'], 'rab_items_revision_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rab_items');
    }
};
