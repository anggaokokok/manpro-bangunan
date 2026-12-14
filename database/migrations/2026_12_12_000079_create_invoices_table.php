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
        // Timestamp ketat sesudah financial_transactions (...000078):
        // termin/invoice adalah dokumen keuangan Tahap 7 yang lahir
        // dari OpnamePeriod Approved (Task 2) dan menjadi target
        // penerimaan kas Task 4. `number` nullable dan unik: null
        // selama Draft, dialokasikan DocumentNumberService hanya
        // saat submit (Task 3, protokol P-12). Nominal header adalah
        // jumlah baris termin yang tersimpan — snapshot yang tidak
        // pernah dihitung ulang sesudah terbit. `currency_code`
        // selalu mata uang proyek (kontrak wajib se-mata-uang).
        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('contract_id')->constrained('contracts')->restrictOnDelete();
            $table->foreignId('opname_period_id')->constrained('opname_periods')->restrictOnDelete();
            $table->string('number')->nullable()->unique();
            // Draft|Submitted|Approved|Rejected|Paid|Cancelled
            // (konstanta STATUS_* pada model); transisi hanya lewat
            // InvoiceService (Task 2 fondasi, Task 3 submit/approval).
            $table->string('status')->default('Draft');
            $table->date('invoice_date');
            $table->string('currency_code');
            $table->decimal('retention_percent_snapshot', 5, 2);
            $table->decimal('contract_current_value_snapshot', 18, 2);
            $table->decimal('gross_amount', 18, 2);
            $table->decimal('retention_amount', 18, 2);
            $table->decimal('net_amount', 18, 2);
            $table->string('tax_invoice_number')->nullable();
            $table->date('tax_invoice_date')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['project_id', 'status']);
            $table->index(['project_id', 'invoice_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
