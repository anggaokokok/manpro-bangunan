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
        // Timestamp ketat sesudah notification_logs (...000083) dan seluruh
        // tabel induk (companies/branches/projects/users pada migrasi
        // fondasi) yang dirujuk FK-nya.
        //
        // Catatan serah terima proyek Tahap 8 (§9.7): tepat satu baris
        // bertipe PHO dan/atau satu baris FHO per proyek — unique
        // (project_id, type) adalah pengunci database-nya, tanpa kolom
        // status (lifecycle serah terima hanya pencatatan, bukan mesin
        // status; status proyek tetap Draft|Active|Closed).
        Schema::create('project_handovers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->string('type');
            $table->date('handover_date');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['project_id', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_handovers');
    }
};
