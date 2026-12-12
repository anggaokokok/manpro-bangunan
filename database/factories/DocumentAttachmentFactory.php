<?php

namespace Database\Factories;

use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Factory lampiran: attachable (Company) dibuat unik per baris agar
 * assertion usableForGate per pasangan attachable+type deterministik
 * (catatan penulisan brief Task 7). State status tersedia per test;
 * override `status` per create tetap bekerja seperti test brief.
 *
 * @extends Factory<DocumentAttachment>
 */
class DocumentAttachmentFactory extends Factory
{
    protected $model = DocumentAttachment::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => null,
            'attachable_type' => Company::class,
            'attachable_id' => Company::factory(),
            'type' => 'other',
            'title' => fake()->sentence(3),
            'file_path' => 'documents/factory/'.Str::uuid().'.pdf',
            'original_name' => 'factory.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'revision_number' => 1,
            'status' => DocumentAttachment::STATUS_DRAFT,
            'issuer' => fake()->company(),
            'uploaded_by' => User::factory(),
            'submitted_at' => null,
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
            'supersedes_id' => null,
            'register_number' => null,
            'meta' => null,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DocumentAttachment::STATUS_DRAFT,
        ]);
    }

    public function submitted(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DocumentAttachment::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ]);
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DocumentAttachment::STATUS_APPROVED,
            'submitted_at' => now(),
            'approved_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DocumentAttachment::STATUS_REJECTED,
            'submitted_at' => now(),
            'rejection_reason' => 'Ditolak oleh factory.',
        ]);
    }

    public function superseded(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DocumentAttachment::STATUS_SUPERSEDED,
            'submitted_at' => now(),
        ]);
    }
}
