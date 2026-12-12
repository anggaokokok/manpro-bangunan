<?php

namespace Database\Seeders;

use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyContext;
use Illuminate\Database\Seeder;

class FoundationAdminSeeder extends Seeder
{
    /**
     * Buat admin fondasi/platform dari env FOUNDATION_ADMIN_*.
     * Nilai default di .env.example hanya kredensial dev lokal;
     * wajib diganti dengan kredensial kuat di luar dev lokal.
     */
    public function run(): void
    {
        $email = env('FOUNDATION_ADMIN_EMAIL', 'admin@manpro.local');
        $password = env('FOUNDATION_ADMIN_PASSWORD', 'password');

        // Admin platform selalu tanpa company/branch, apa pun konteks
        // pemanggil seeder (fill-on-create HasCompanyBranch tidak boleh mengisinya).
        /** @var CompanyContext $context */
        $context = app(CompanyContext::class);
        /** @var User $user */
        $user = $context->runWith(null, null, null, fn (): User => User::firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Foundation Admin',
                'password' => $password,
                'company_id' => null,
                'branch_id' => null,
                'is_active' => true,
            ],
        ));

        Role::firstOrCreate([
            'name' => 'Direksi',
            'guard_name' => 'web',
        ]);

        if (! $user->hasRole('Direksi')) {
            $user->assignRole('Direksi');
        }
    }
}
