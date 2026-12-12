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
        // Timestamp ketat sesudah projects (...000028) dan contracts
        // (...000031) yang dirujuk FK-nya.
        Schema::create('rab_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Snapshot tautan kontrak saat revisi dibuat; bila terisi
            // wajib kontrak milik proyek yang sama (guard service).
            $table->foreignId('contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            // Urut per proyek, dihitung service di dalam transaksi
            // dengan proyek terkunci; unik permanen per proyek.
            $table->unsignedInteger('revision_number');
            $table->string('title');
            $table->string('status')->default('Draft');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['project_id', 'revision_number'], 'rab_revisions_project_number_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rab_revisions');
    }
};
