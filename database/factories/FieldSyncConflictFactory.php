<?php

namespace Database\Factories;

use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FieldSyncConflict>
 */
class FieldSyncConflictFactory extends Factory
{
    protected $model = FieldSyncConflict::class;

    /**
     * company/project/actor tidak otomatis se-scope (pola
     * DailyReportFactory): fixture wajib override eksplisit agar
     * company/branch sejalan dengan proyek dan pengirimnya.
     * Jalur resmi pembuatan tetap FieldSyncService::syncBatch
     * (detektor konflik + ringkasan payload).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'project_id' => null,
            'actor_id' => User::factory(),
            'client_uuid' => fake()->uuid(),
            'reason_code' => 'PERIOD_CLOSED',
            'payload' => [],
            'status' => FieldSyncConflict::STATUS_OPEN,
            'resolved_by' => null,
            'resolved_at' => null,
        ];
    }
}
