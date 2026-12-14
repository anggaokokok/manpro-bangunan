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
        // Migrasi alter Tahap 7 Task 6: kolom status pelunasan
        // pada payroll_entries. Timestamp ketat sesudah FK
        // penutup financial_transactions (...000081) dan sesudah
        // tabel payroll_entries (...000077) pemilik kolom.
        // NOT NULL default 'Open': baris existing terisi 'Open'
        // tanpa mengubah amount historis; transisi
        // PartiallyPaid/Paid sesudahnya hanya ditulis domain
        // keuangan lewat FinancialTransactionService::payPayroll.
        Schema::table('payroll_entries', function (Blueprint $table): void {
            $table->string('status')->default('Open')->after('currency_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payroll_entries', function (Blueprint $table): void {
            $table->dropColumn('status');
        });
    }
};
