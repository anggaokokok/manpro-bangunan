<?php

namespace Database\Factories;

use App\Domains\Master\Models\Company;
use App\Domains\Notifications\Models\NotificationLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationLog>
 */
class NotificationLogFactory extends Factory
{
    protected $model = NotificationLog::class;

    /**
     * Define the model's default state.
     *
     * company tidak otomatis se-scope (pola factory lain): fixture
     * wajib override eksplisit bila assertion scope penting.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'channel' => NotificationLog::CHANNEL_EMAIL,
            'type' => NotificationLog::TYPE_APPROVAL_SLA_BREACHED,
            'subject_type' => null,
            'subject_id' => null,
            'recipient' => fake()->safeEmail(),
            'payload' => [],
            'status' => NotificationLog::STATUS_SENT,
            'error_message' => null,
            'actor_id' => null,
            'sent_at' => now(),
        ];
    }
}
