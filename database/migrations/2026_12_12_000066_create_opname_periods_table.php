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
        // Timestamp ketat sesudah ...000065 (progress_entries);
        // FK penutup progress_entries.opname_period_id menyusul di
        // migrasi terpisah ...000067 (ruling K1, pola FK penutup
        // ...000058). Kelompok opname adalah header pengajuan
        // approval `opname_period` (Task 4 Tahap 5): entry Draft
        // dikelompokkan per periode proyek, diajukan, dan
        // difinalisasi Task 5.
        Schema::create('opname_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Proyek pemilik kelompok diturunkan company/branch-nya:
            // restrictOnDelete mengikuti preseden FK proyek dokumen.
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            // Nomor dokumen kanonis dari DocumentNumberService
            // (protokol P-12, dialokasikan service sebelum transaksi
            // pembuatan); unik sebagai backstop DB.
            $table->string('number')->unique();
            // Weekly|Monthly (konstanta PERIOD_TYPE_* pada model).
            $table->string('period_type');
            $table->date('period_start');
            $table->date('period_end');
            // Draft|Submitted|Approved|Rejected (konstanta
            // STATUS_* pada model); Approved/Rejected hanya lewat
            // finalisasi approval Task 5.
            $table->string('status')->default('Draft');
            // Pengaju kelompok saat submit (diisi Task 4).
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('submitted_at')->nullable();
            // Penyelesai approval (diisi Task 5).
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Mempercepat pemeriksaan overlap periode per proyek
            // di service (penegakan tetap manual di service).
            $table->index(['project_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('opname_periods');
    }
};
