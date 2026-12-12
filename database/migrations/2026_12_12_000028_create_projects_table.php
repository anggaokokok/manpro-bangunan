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
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code');
            $table->string('name');
            // Klien dan PM proyek adalah master acuan wajib: proyek tidak
            // boleh yatim bila master acuannya dihapus fisik; arsip UI
            // adalah soft-delete pada master itu sendiri.
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('project_manager_id')->constrained('users')->restrictOnDelete();
            $table->decimal('estimated_value', 18, 2)->nullable();
            $table->string('currency_code')->default('IDR');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status')->default('Draft');
            $table->timestamps();
            $table->softDeletes();

            // Unique kode proyek per company bersifat permanen, termasuk
            // baris terarsip/soft-deleted (pola master T9): kode yang
            // sudah dipakai tidak dapat dipakai ulang se-company.
            $table->unique(['company_id', 'code'], 'projects_company_code_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
