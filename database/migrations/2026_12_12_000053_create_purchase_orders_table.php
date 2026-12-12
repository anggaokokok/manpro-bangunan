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
        // Timestamp ketat sesudah ...000052 (migrasi sequential terakhir);
        // FK ke companies/branches/projects/contracts/suppliers/
        // subcontractors/users yang semuanya lebih awal.
        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik PO: restrictOnDelete mengikuti preseden
            // FK proyek dokumen pengadaan (...000050).
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Kontrak opsional milik proyek yang sama (divalidasi
            // service); nullOnDelete karena rujukan PO ke kontrak
            // bukan identitas baris.
            $table->foreignId('contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            $table->string('type')->default('material');
            // Pihak PO: material memakai supplier, subkon memakai
            // subcontractor (Task 5); salah satu terisi bergantung type.
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('subcontractor_id')->nullable()->constrained('subcontractors')->nullOnDelete();
            // Nomor dokumen dari DocumentNumberService tipe
            // `purchase_order`, terisi hanya saat Issued (Task 4);
            // nullable unik selama Draft.
            $table->string('number')->nullable()->unique();
            $table->string('status')->default('Draft');
            $table->string('currency_code')->default('IDR');
            // Snapshot kurs ke mata uang proyek saat terbit (Task 4);
            // null selama Draft.
            $table->decimal('exchange_rate_to_project', 18, 6)->nullable();
            $table->date('order_date');
            // Penerbit PO (diisi Task 4 saat issue).
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('issued_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
