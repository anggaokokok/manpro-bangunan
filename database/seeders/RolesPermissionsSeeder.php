<?php

namespace Database\Seeders;

use App\Domains\Master\Models\Role;
use App\Domains\Master\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RolesPermissionsSeeder extends Seeder
{
    /**
     * Seed sembilan peran generik kanonis (spec §14.1 + Engineering §6a).
     *
     * Direksi menerima seluruh katalog permission. Peran lain hanya menerima
     * approvals.requests.approve pada Tahap 1; rantai approval konkret dan
     * remap permission per peran ditentukan konfigurasi Task 8/admin.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionCatalog::all() as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        $roles = [
            'Direksi',
            'Project Manager',
            'Pelaksanaan/Site',
            'Quality Control',
            'Logistik/Gudang',
            'Keuangan',
            'SDM Lapangan',
            'K3',
            'Engineering',
        ];

        foreach ($roles as $roleName) {
            $role = Role::firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'web',
            ]);

            if ($roleName === 'Direksi') {
                $role->syncPermissions(PermissionCatalog::all());
            } else {
                $role->syncPermissions(['approvals.requests.approve']);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
