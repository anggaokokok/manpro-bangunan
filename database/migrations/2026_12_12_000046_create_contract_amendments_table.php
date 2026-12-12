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
        Schema::create('contract_amendments', function (Blueprint $table): void {
            $table->id();
            // Turunan kontrak (ditulis ContractAmendmentService dari
            // kontrak, bukan dari form/data).
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contract_id')->constrained('contracts')->restrictOnDelete();
            // Revisi sumber VO: revisi Approved yang disalin.
            $table->foreignId('source_rab_revision_id')->constrained('rab_revisions')->restrictOnDelete();
            // Revisi hasil VO (salinan Draft yang diajukan lewat
            // approval rab_revision); UNIQUE: satu revisi hasil
            // hanya tertaut ke satu amendment (resubmit VO tetap
            // pada baris amendment yang sama, ruling C-04).
            $table->foreignId('rab_revision_id')->nullable()->constrained('rab_revisions')->restrictOnDelete();
            // Nomor dokumen dari DocumentNumberService tipe amendment.
            $table->string('number')->unique();
            $table->string('title');
            $table->text('reason');
            $table->date('effective_date')->nullable();
            // Delta nilai VO; sementara '0.00' sampai mirror hasil
            // approval menghitung ulang dari total revisi hasil vs
            // revisi sumber. contracts.value tidak pernah diubah.
            $table->decimal('change_amount', 18, 2)->default(0);
            $table->string('status')->default('Draft');
            $table->timestamps();
            $table->softDeletes();

            $table->unique('rab_revision_id', 'contract_amendments_result_revision_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contract_amendments');
    }
};
