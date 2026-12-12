<?php

namespace Tests\Feature\Master;

use App\Domains\Master\Filament\Resources\Pages\CreateClient;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Master\Support\PermissionCatalog;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MasterPartiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_a_user_cannot_see_branch_b_client(): void
    {
        $company = Company::factory()->create();
        $a = Branch::factory()->create(['company_id' => $company->id]);
        $b = Branch::factory()->create(['company_id' => $company->id]);
        Client::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id, 'name' => 'Klien A']);
        Client::factory()->create(['company_id' => $company->id, 'branch_id' => $b->id, 'name' => 'Klien B']);

        $userA = User::factory()->create(['company_id' => $company->id, 'branch_id' => $a->id]);

        // Ruling P-19: user penguji diberi tepat permission yang relevan
        // (tanpa peran Direksi) agar kegagalan can('view') benar-benar
        // karena scope cabang, bukan karena permission hilang.
        $this->seed(RolesPermissionsSeeder::class);
        $userA->givePermissionTo('master.clients.view');

        $this->useCompanyContext($userA);

        $this->assertSame(['Klien A'], Client::query()->pluck('name')->all());

        $clientA = Client::query()->where('name', 'Klien A')->first();
        $clientB = Client::query()->withoutGlobalScopes()->where('name', 'Klien B')->first();

        // Kontrol positif: permission ada dan record se-cabang boleh dilihat.
        $this->assertTrue($userA->can('view', $clientA));
        $this->assertFalse($userA->can('view', $clientB));
    }

    public function test_master_code_unique_per_company_but_not_across_companies(): void
    {
        $c1 = Company::factory()->create();
        $c2 = Company::factory()->create();
        Supplier::factory()->create(['company_id' => $c1->id, 'code' => 'SUP-01']);

        // Kode sama pada company berbeda berhasil (sisi lintas-company).
        $other = Supplier::factory()->create(['company_id' => $c2->id, 'code' => 'SUP-01']);
        $this->assertSame('SUP-01', $other->code);
        $this->assertSame((int) $c2->id, (int) $other->company_id);

        // Duplikat se-company ditolak unique (company_id, code).
        $this->expectException(QueryException::class);
        Supplier::factory()->create(['company_id' => $c1->id, 'code' => 'SUP-01']);
    }

    public function test_archived_master_code_cannot_be_reused_within_same_company(): void
    {
        // Unique kode bersifat permanen termasuk baris terarsip/soft-deleted:
        // kode terarsip tidak bisa dipakai ulang untuk record baru.
        $company = Company::factory()->create();
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'code' => 'SUP-ARC']);

        $supplier->delete();

        $this->expectException(QueryException::class);
        Supplier::factory()->create(['company_id' => $company->id, 'code' => 'SUP-ARC']);
    }

    public function test_master_party_changes_write_exactly_one_audit_row_per_change(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id, 'name' => 'Klien Audit']);

        $rowsFor = fn (): int => AuditLog::query()
            ->where('auditable_type', Client::class)
            ->where('auditable_id', $client->id)
            ->count();

        $this->assertSame(1, $rowsFor());

        $client->update(['name' => 'Klien Audit Baru']);
        $this->assertSame(2, $rowsFor());

        $client->delete();
        $this->assertSame(3, $rowsFor());
    }

    public function test_soft_delete_archives_master_without_physical_removal(): void
    {
        $company = Company::factory()->create();
        $worker = Worker::factory()->create(['company_id' => $company->id, 'name' => 'Bambang']);

        $worker->delete();

        $this->assertSame(0, Worker::query()->where('name', 'Bambang')->count());
        $this->assertSame(1, Worker::withTrashed()->where('name', 'Bambang')->count());
        $this->assertNotNull(Worker::withTrashed()->where('name', 'Bambang')->first()->deleted_at);
    }

    public function test_permission_catalog_contains_twenty_master_party_permissions(): void
    {
        // Kanonis: 5 entitas x 4 aksi (view/create/update/delete) = 20,
        // mengikuti hitungan Interfaces brief (bukan angka 25 pada Step 3).
        $expected = [];

        foreach (['clients', 'suppliers', 'subcontractors', 'workers', 'equipment'] as $resource) {
            foreach (['view', 'create', 'update', 'delete'] as $action) {
                $expected[] = "master.{$resource}.{$action}";
            }
        }

        // Test ini hanya mengunci 20 permission pihak Task 9. Permission
        // master.* lain ditambahkan task pemilik berikutnya (mis. units/
        // categories/materials pada Task 10) dan diasertakan di test
        // task masing-masing, agar penambahan itu tidak mematahkan test ini.
        $this->assertSame(
            $expected,
            array_values(array_filter(
                PermissionCatalog::all(),
                fn (string $permission): bool => in_array($permission, $expected, true)
            ))
        );
    }

    public function test_filament_create_client_with_duplicate_code_same_company_is_validation_error(): void
    {
        // Paket D1: duplikat (company_id, code) pada form master wajib
        // menjadi validation error, bukan QueryException HTTP 500.
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        Client::factory()->create(['company_id' => $company->id, 'code' => 'CLI-DUP']);

        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('master.clients.view');
        $actor->givePermissionTo('master.clients.create');
        $this->actingAs($actor);

        // Render via HTTP dulu (pola suite): menghangatkan panel
        // Filament agar mount Livewire::test halaman create sah.
        $this->get('/admin/clients/create')->assertOk();

        Livewire::test(CreateClient::class)
            ->fillForm([
                'code' => 'CLI-DUP',
                'name' => 'Klien Duplikat',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['code']);

        $this->assertSame(1, Client::query()->where('code', 'CLI-DUP')->count());
    }

    public function test_filament_create_client_submit_persists_row_with_actor_company_scope(): void
    {
        // Paket G: satu master T9 create submit lewat UI berhasil —
        // baris DB ada dan company terisi scope aktor terikat.
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();

        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $actor->givePermissionTo('master.clients.view');
        $actor->givePermissionTo('master.clients.create');
        $this->actingAs($actor);

        $this->get('/admin/clients/create')->assertOk();

        Livewire::test(CreateClient::class)
            ->fillForm([
                'code' => 'CLI-UI-01',
                'name' => 'Klien UI',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('clients', [
            'company_id' => $company->id,
            'code' => 'CLI-UI-01',
            'name' => 'Klien UI',
        ]);
    }

    public function test_all_master_party_resources_are_registered_in_panel(): void
    {
        $this->seed(\Database\Seeders\RolesPermissionsSeeder::class);
        $direksi = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $direksi->assignRole('Direksi');

        foreach (['/admin/clients', '/admin/suppliers', '/admin/subcontractors', '/admin/workers', '/admin/equipment'] as $url) {
            $this->actingAs($direksi)->get($url)->assertOk();
        }
    }
}
