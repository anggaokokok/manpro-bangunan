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
        // Timestamp ketat sesudah payroll_entries (...000077):
        // tabel kas adalah fondasi Tahap 7 yang semua penerimaan
        // termin, pembayaran hutang/upah, pelepasan retensi, dan
        // kas manual sesudahnya menulis lewatnya.
        //
        // Ledger append-only TANPA SoftDeletes dan tanpa kolom
        // status: arah dipisah oleh `direction`, `amount` absolut
        // > 0 pada currency transaksi, `exchange_rate_to_project`
        // adalah snapshot kurs beku pada tanggal transaksi, dan
        // `amount_project_currency` adalah hasil bcmul(amount,
        // rate, 2). Kolom `allocation_*` adalah konversi ke mata
        // uang target alokasi (diisi task pembayaran pemiliknya).
        // Kolom `invoice_id` SENGAJA tanpa FK constraint pada
        // migrasi ini: tabel invoices lahir di Task 2, FK penutup
        // ditambahkan Task 2 pada kolom ini (ruling P4).
        Schema::create('financial_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->string('direction');
            $table->string('category');
            $table->date('transaction_date');
            $table->decimal('amount', 18, 2);
            $table->string('currency_code');
            $table->decimal('exchange_rate_to_project', 18, 6);
            $table->decimal('amount_project_currency', 18, 2);
            $table->decimal('allocation_amount', 18, 2)->nullable();
            $table->string('allocation_currency_code')->nullable();
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('payable_id')->nullable()->constrained('payables')->restrictOnDelete();
            // Tanpa FK constraint (P4): FK penutup sesudah tabel
            // invoices di Task 2 dengan timestamp ketat sesudahnya.
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->foreignId('payroll_entry_id')->nullable()->constrained('payroll_entries')->restrictOnDelete();
            $table->foreignId('contract_id')->nullable()->constrained('contracts')->restrictOnDelete();
            $table->string('retention_stage')->nullable();
            $table->string('counterparty_name')->nullable();
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'transaction_date']);
            $table->index('invoice_id');
            $table->index('payable_id');
            $table->index('payroll_entry_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('financial_transactions');
    }
};
