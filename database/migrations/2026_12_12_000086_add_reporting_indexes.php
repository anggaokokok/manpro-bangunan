<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks aditif untuk query bernama laporan (Task 10 butir 8):
 * kurva Task 1 membaca entry Approved per item revisi berjalan,
 * scan SLA Task 5 + hitungan pending Task 2 memindai
 * approval_requests berstatus Pending menurut submitted_at, dan
 * scan jaminan Task 5 memindai contract_guarantees menurut
 * expires_on. Hanya tiga indeks bernama ini — tanpa indeks
 * spekulatif lain. `down()` menjatuhkannya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('progress_entries', function (Blueprint $table): void {
            $table->index(['rab_item_id', 'status', 'opname_period_id'], 'progress_entries_rab_item_status_opname_idx');
        });

        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->index(['status', 'submitted_at'], 'approval_requests_status_submitted_idx');
        });

        Schema::table('contract_guarantees', function (Blueprint $table): void {
            $table->index(['expires_on'], 'contract_guarantees_expires_on_idx');
        });
    }

    public function down(): void
    {
        Schema::table('progress_entries', function (Blueprint $table): void {
            $table->dropIndex('progress_entries_rab_item_status_opname_idx');
        });

        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->dropIndex('approval_requests_status_submitted_idx');
        });

        Schema::table('contract_guarantees', function (Blueprint $table): void {
            $table->dropIndex('contract_guarantees_expires_on_idx');
        });
    }
};
