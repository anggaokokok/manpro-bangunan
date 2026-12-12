<?php

namespace Database\Seeders;

use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyContext;
use Illuminate\Database\Seeder;
use RuntimeException;

class FoundationAdminSeeder extends Seeder
{
    /**
     * Buat/koreksi admin fondasi/platform dari env FOUNDATION_ADMIN_*.
     * Env wajib diisi dan berhenti dengan jelas bila kosong; kredensial
     * default hanya hidup di .env.example untuk dev lokal.
     * Record dibuat deterministik: company/branch null, aktif, peran Direksi.
     */
    public function run(): void
    {
        $email = env('FOUNDATION_ADMIN_EMAIL');
        $password = env('FOUNDATION_ADMIN_PASSWORD');

        if (! filled($email) || ! filled($password)) {
            throw new RuntimeException(
                'FOUNDATION_ADMIN_EMAIL dan FOUNDATION_ADMIN_PASSWORD wajib diisi untuk menjalankan FoundationAdminSeeder.'
            );
        }

        Role::firstOrCreate([
            'name' => 'Direksi',
            'guard_name' => 'web',
        ]);

        // Admin platform selalu tanpa company/branch, apa pun konteks
        // pemanggil seeder (fill-on-create HasCompanyBranch tidak boleh mengisinya).
        /** @var CompanyContext $context */
        $context = app(CompanyContext::class);
        /** @var User $user */
        $user = $context->runWith(null, null, null, fn (): User => User::updateOrCreate(
            ['email' => $email],
            [
                'name' => 'Foundation Admin',
                'password' => $password,
                'company_id' => null,
                'branch_id' => null,
                'is_active' => true,
            ],
        ));

        $user->syncRoles(['Direksi']);
    }
}
