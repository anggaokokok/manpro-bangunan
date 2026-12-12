<?php

namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\Pages\CreateContract;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Services\ContractService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_contract_allocates_number_before_creation_and_derives_scope_from_project(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001', 'currency_code' => 'IDR',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        $contract = app(ContractService::class)->create([
            'project_id' => $project->id,
            'value' => '1250000000.00',
            'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
            'retention_percent' => '5.00',
            'retention_release_schedule' => [
                ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => ['BA PHO tertanda']],
                ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => ['Masa pemeliharaan selesai', 'BA FHO tertanda']],
            ],
            'payment_term_days' => 30,
            'payment_term_description' => 'Termin bulanan berdasar opname approved.',
            'guarantees' => [[
                'type' => 'Performance', 'amount' => '62500000.00', 'issuer' => 'Bank Contoh',
                'issued_date' => '2026-01-20', 'expires_on' => '2027-03-01',
            ]],
        ], $actor);

        $this->assertSame('KNS-JKT-PRJ001-CONTRACT-2026-000001', $contract->number);
        $this->assertSame($branch->id, $contract->branch_id);
        $this->assertSame('IDR', $contract->currency_code);
        $this->assertSame('1250000000.00', $contract->currentValue());
        $this->assertSame('Draft', $contract->status);
        $this->assertSame(1, $contract->guarantees()->count());
        $this->assertSame($project->id, $contract->project->id);
        $this->assertSame($contract->id, $project->fresh()->contract->id);
    }

    public function test_second_primary_contract_for_same_project_is_rejected(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ContractService::class);
        $service->create(['project_id' => $project->id, 'value' => '100.00', 'retention_percent' => '0.00'], $actor);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('PROJECT_ALREADY_HAS_CONTRACT');
        $service->create(['project_id' => $project->id, 'value' => '200.00', 'retention_percent' => '0.00'], $actor);
    }

    public function test_retention_schedule_exceeding_retention_percent_is_rejected(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);

        try {
            app(ContractService::class)->create([
                'project_id' => $project->id, 'value' => '100.00', 'retention_percent' => '2.00',
                'retention_release_schedule' => [['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []]],
            ], $actor);
            $this->fail('Jadwal retensi melebihi persen retensi harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('RETENTION_SCHEDULE_EXCEEDS_RETENTION', $e->getMessage());
            // Validasi wajib selesai sebelum alokasi nomor (P-12): tak ada nomor terbakar.
            $this->assertSame(0, IssuedDocumentNumber::query()->count());
            $this->assertSame(0, Contract::query()->count());
        }
    }

    public function test_guarantee_expiry_status_boundaries_without_any_notification(): void
    {
        $guarantee = ContractGuarantee::factory()->create(['expires_on' => '2026-12-31']);

        $this->assertSame('Active', $guarantee->guaranteeStatus(new \DateTimeImmutable('2026-11-30')));
        $this->assertSame('ExpiringSoon', $guarantee->guaranteeStatus(new \DateTimeImmutable('2026-12-01')));
        $this->assertSame('ExpiringSoon', $guarantee->guaranteeStatus(new \DateTimeImmutable('2026-12-31')));
        $this->assertSame('Expired', $guarantee->guaranteeStatus(new \DateTimeImmutable('2027-01-01')));
    }

    public function test_filament_create_contract_submit_persists_contract_and_guarantee(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001', 'currency_code' => 'IDR',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['contract.contracts.view', 'contract.contracts.create']);
        $this->actingAs($actor);
        $this->get('/admin/contracts/create')->assertOk();

        Livewire::test(CreateContract::class)
            ->fillForm([
                'project_id' => $project->id,
                'value' => '1250000000.00',
                'start_date' => '2026-02-01',
                'end_date' => '2027-01-31',
                'retention_percent' => '5.00',
                'guarantees' => [[
                    'type' => 'Performance',
                    'amount' => '62500000.00',
                    'issuer' => 'Bank Contoh',
                    'issued_date' => '2026-01-20',
                    'expires_on' => '2027-03-01',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('contracts', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'number' => 'KNS-JKT-PRJ001-CONTRACT-2026-000001',
            'value' => '1250000000.00',
            'currency_code' => 'IDR',
            'retention_percent' => '5.00',
            'status' => 'Draft',
        ]);
        $this->assertDatabaseHas('contract_guarantees', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'amount' => '62500000.00',
            'currency_code' => 'IDR',
            'issuer' => 'Bank Contoh',
            'type' => 'Performance',
        ]);
        $this->assertSame(1, ContractGuarantee::query()->count());
    }

    public function test_closed_project_rejects_contract_create_and_add_guarantee_without_burning_number(): void
    {
        $company = Company::factory()->create();
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ContractService::class);

        // Create pada proyek Closed: ditolak sebelum alokasi nomor.
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'status' => Project::STATUS_CLOSED,
        ]);

        try {
            $service->create([
                'project_id' => $closedProject->id, 'value' => '100.00', 'retention_percent' => '0.00',
            ], $actor);
            $this->fail('Create kontrak pada proyek Closed harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertSame(0, IssuedDocumentNumber::query()->count());
        $this->assertSame(0, Contract::query()->count());

        // AddGuarantee sesudah proyek pemilik kontrak ditutup.
        $project = Project::factory()->create(['company_id' => $company->id]);
        $contract = $service->create([
            'project_id' => $project->id, 'value' => '100.00', 'retention_percent' => '0.00',
        ], $actor);
        $project->update(['status' => Project::STATUS_CLOSED]);

        try {
            $service->addGuarantee($contract->id, [
                'amount' => '10.00', 'issuer' => 'Bank Contoh', 'issued_date' => '2026-01-01', 'expires_on' => '2027-01-01',
            ], $actor);
            $this->fail('AddGuarantee pada proyek Closed harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertSame(0, ContractGuarantee::query()->count());
    }

    public function test_activate_from_wrong_status_is_rejected_and_status_unchanged(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $service = app(ContractService::class);
        $contract = $service->create([
            'project_id' => $project->id, 'value' => '100.00', 'retention_percent' => '0.00',
        ], $actor);
        $service->activate($contract->id, $actor);

        try {
            $service->activate($contract->id, $actor);
            $this->fail('Activate dari status Active harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('CONTRACT_STATUS_INVALID_TRANSITION', $e->getMessage());
        }

        $this->assertSame('Active', $contract->fresh()->status);
    }
}
