<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Kolom bukti bernama `type` sesuai Interfaces Task 7; tuple unik
     * (attachable_type, attachable_id, type, revision_number) adalah
     * constraint unique yang diruling sebagai document_type pada tuple itu.
     * project_id sengaja polos tanpa FK: entitas Project Tahap 2
     * menambahkan FK lewat migrasi baru.
     */
    public function up(): void
    {
        Schema::create('document_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->morphs('attachable');
            $table->string('type');
            $table->string('title')->nullable();
            $table->string('file_path');
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedInteger('revision_number');
            $table->string('status')->default('Draft');
            $table->string('issuer')->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('supersedes_id')->nullable()->constrained('document_attachments')->nullOnDelete();
            $table->string('register_number')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(
                ['attachable_type', 'attachable_id', 'type', 'revision_number'],
                'document_attachments_document_type_revision_unique'
            );
            $table->index(['company_id', 'branch_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_attachments');
    }
};
