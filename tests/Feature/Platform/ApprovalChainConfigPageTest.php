<?php

namespace Tests\Feature\Platform;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression halaman konfigurasi rantai persetujuan: baris
 * hasil ApprovalConfigService::seedDefault (steps berupa array
 * JSON) harus tampil 200 sebagai aktor platform maupun aktor
 * company-bound — kolom "Jumlah langkah" tidak boleh melempar
 * TypeError saat merender baris.
 */
class ApprovalChainConfigPageTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        $this->company = Company::factory()->create(['code' => 'DEMO']);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id, 'code' => 'JKT']);
        app(ApprovalConfigService::class)->seedDefault('invoice', (int) $this->company->id, [
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);
        app(ApprovalConfigService::class)->seedDefault('document_attachment', (int) $this->company->id, [
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);
    }

    public function test_platform_direksi_can_open_approval_chain_configs_with_seeded_rows(): void
    {
        $actor = User::factory()->create(['company_id' => null, 'branch_id' => null, 'is_active' => true]);
        $actor->assignRole('Direksi');

        $this->actingAs($actor)
            ->get('/admin/approval-chain-configs')
            ->assertOk()
            ->assertSee('invoice')
            ->assertSee('document_attachment');
    }

    public function test_company_bound_direksi_can_open_approval_chain_configs_with_seeded_rows(): void
    {
        $actor = User::factory()->create([
            'company_id' => $this->company->id, 'branch_id' => null, 'is_active' => true,
        ]);
        $actor->assignRole('Direksi');

        $this->actingAs($actor)
            ->get('/admin/approval-chain-configs')
            ->assertOk()
            ->assertSee('invoice');
    }
}
