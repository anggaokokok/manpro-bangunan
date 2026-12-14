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
        // Timestamp ketat sesudah attendances (...000076, ruling C-4:
        // ...000077 Task 8 sesudah Task 7).
        //
        // PayrollEntry adalah upah MANUAL per periode: rekap kewajiban
        // kepada pekerja/subkon, BUKAN transaksi kas. Sengaja TIDAK ADA
        // FK ke `payables` dan TIDAK ADA kolom pembayaran/status — kas
        // upah adalah domain keuangan Tahap 7 yang membaca baris ini
        // sebagai sumber kewajiban. Master Worker/Subcontractor tidak
        // membawa field tarif, sehingga `amount` adalah nilai manual
        // per entri apa adanya (tanpa hitung tarif x hari, tanpa
        // derivasi dari Attendance, tanpa BPJS/pajak). Duplikat
        // (orang, periode) diperbolehkan sebagai baris kewajiban
        // terpisah (ruling C-7) — karenanya TIDAK ADA unique
        // orang+periode di tabel ini. `currency_code` adalah snapshot
        // mata uang proyek saat create.
        Schema::create('payroll_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->string('number')->unique();
            $table->foreignId('worker_id')->nullable()->constrained('workers')->restrictOnDelete();
            $table->foreignId('subcontractor_id')->nullable()->constrained('subcontractors')->restrictOnDelete();
            $table->foreignId('rab_item_id')->nullable()->constrained('rab_items')->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('amount', 18, 2);
            $table->string('currency_code');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_entries');
    }
};
