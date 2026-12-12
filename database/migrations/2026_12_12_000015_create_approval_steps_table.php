<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot satu langkah rantai saat submit: role_name disimpan
     * sebagai string (tidak ada FK ke tabel roles pada step), sehingga
     * perubahan konfigurasi/peran sesudahnya tidak mengubah pengajuan
     * yang sedang berjalan.
     */
    public function up(): void
    {
        Schema::create('approval_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('approval_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('step_order');
            $table->string('role_name');
            $table->string('label');
            $table->string('status')->default('Pending');
            $table->foreignId('acted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acted_at')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('on_behalf_of')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['approval_request_id', 'step_order'],
                'approval_steps_request_order_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('approval_steps');
    }
};
