<?php

namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\Pages\CreateTender;
use App\Domains\Contract\Filament\Resources\Pages\CreateTenderBid;
use App\Domains\Contract\Filament\Resources\Pages\CreateTenderClarification;
use App\Domains\Contract\Filament\Resources\Pages\ListTenders;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderBid;
use App\Domains\Contract\Models\TenderParticipant;
use App\Domains\Contract\Services\TenderService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class TenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_award_creates_project_and_active_contract_from_winning_bid(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $pm = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);

        $tender = $service->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TND001',
            'title' => 'Gedung Contoh', 'client_id' => $client->id, 'estimated_value' => '1000000000.00',
            'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Menang Jaya'], $actor);
        $loser = $service->submitBid($participant->id, [
            'amount' => '950000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
        ], $actor);
        $winner = $service->submitBid($participant->id, [
            'amount' => '900000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-12',
        ], $actor);
        $clarification = $service->addClarification($tender->id, ['question' => 'Apakah termasuk fondasi?'], $actor);
        $service->answerClarification($clarification->id, 'Termasuk, sesuai spesifikasi tender.', $actor);
        $this->assertSame('Answered', $clarification->fresh()->status);
        $this->assertCount(2, $tender->fresh()->bids);

        $contract = $service->award($tender->id, $winner->id, [
            'project_manager_id' => $pm->id,
            'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
            'retention_percent' => '5.00',
        ], $actor);

        $this->assertSame('Awarded', $tender->fresh()->status);
        $this->assertTrue($winner->fresh()->is_winner);
        $this->assertFalse($loser->fresh()->is_winner);
        $this->assertSame('TND001', $contract->project->code);
        $this->assertSame('900000000.00', $contract->value);
        $this->assertSame('Active', $contract->status);
        $this->assertSame($tender->id, $contract->tender_id);
        $this->assertSame('KNS-JKT-TND001-CONTRACT-2026-000001', $contract->number);
        $this->assertSame($winner->id, $tender->fresh()->awardedBid->id);
        $this->assertSame($contract->id, $tender->fresh()->contract->id);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('TENDER_ALREADY_AWARDED');
        $service->award($tender->id, $winner->id, [
            'project_manager_id' => $pm->id, 'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
            'retention_percent' => '5.00',
        ], $actor);
    }

    public function test_award_with_cross_company_bid_is_rejected_and_creates_nothing(): void
    {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $tender = Tender::factory()->create(['company_id' => $company->id, 'status' => 'Open']);
        $foreignParticipant = TenderParticipant::factory()->create([
            'tender_id' => $tender->id, 'company_id' => $otherCompany->id,
        ]);
        $foreignBid = TenderBid::factory()->create([
            'participant_id' => $foreignParticipant->id, 'tender_id' => $tender->id,
            'company_id' => $otherCompany->id, 'amount' => '100.00',
        ]);
        $pm = User::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $projectsBefore = Project::query()->count();
        $numbersBefore = IssuedDocumentNumber::query()->where('document_type', 'CONTRACT')->count();

        try {
            app(TenderService::class)->award($tender->id, $foreignBid->id, [
                'project_manager_id' => $pm->id, 'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
                'retention_percent' => '5.00',
            ], $actor);
            $this->fail('Award dengan bid lintas-company harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('TENDER_CROSS_COMPANY_BID', $e->getMessage());
        }

        $this->assertSame($projectsBefore, Project::query()->count());
        // Validasi berjalan sebelum alokasi nomor: tidak ada nomor kontrak terbakar.
        $this->assertSame($numbersBefore, IssuedDocumentNumber::query()->where('document_type', 'CONTRACT')->count());
        $this->assertSame('Open', $tender->fresh()->status);
    }

    public function test_award_without_retention_percent_is_rejected_before_numbering(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $pm = User::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);

        $tender = $service->create([
            'company_id' => $company->id, 'code' => 'TNDRET',
            'title' => 'Tanpa Retensi', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Uji'], $actor);
        $bid = $service->submitBid($participant->id, [
            'amount' => '1000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
        ], $actor);

        try {
            $service->award($tender->id, $bid->id, [
                'project_manager_id' => $pm->id,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-31',
            ], $actor);
            $this->fail('Award tanpa retention_percent harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('retention_percent', $e->errors());
        }

        $this->assertSame(0, Project::query()->count());
        $this->assertSame(0, IssuedDocumentNumber::query()->count());
        $this->assertSame('Open', $tender->fresh()->status);
    }

    public function test_award_with_cross_company_project_manager_is_rejected_before_numbering(): void
    {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $foreignPm = User::factory()->create(['company_id' => $otherCompany->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);

        $tender = $service->create([
            'company_id' => $company->id, 'code' => 'TNDPM',
            'title' => 'PM Lintas Company', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Uji'], $actor);
        $bid = $service->submitBid($participant->id, [
            'amount' => '1000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
        ], $actor);
        $numbersBefore = IssuedDocumentNumber::query()->count();

        try {
            $service->award($tender->id, $bid->id, [
                'project_manager_id' => $foreignPm->id,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-31',
                'retention_percent' => '5.00',
            ], $actor);
            $this->fail('Award dengan PM lintas-company harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_MANAGER_OUT_OF_SCOPE', $e->getMessage());
        }

        $this->assertSame($numbersBefore, IssuedDocumentNumber::query()->count());
        $this->assertSame(0, Project::query()->count());
        $this->assertSame('Open', $tender->fresh()->status);
    }

    public function test_submit_bid_after_tender_awarded_is_rejected(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $pm = User::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);

        $tender = $service->create([
            'company_id' => $company->id, 'code' => 'TNDCLS',
            'title' => 'Sudah Award', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Uji'], $actor);
        $bid = $service->submitBid($participant->id, [
            'amount' => '1000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
        ], $actor);
        $service->award($tender->id, $bid->id, [
            'project_manager_id' => $pm->id,
            'start_date' => '2026-02-01', 'end_date' => '2026-12-31',
            'retention_percent' => '5.00',
        ], $actor);

        try {
            $service->submitBid($participant->id, [
                'amount' => '900.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-15',
            ], $actor);
            $this->fail('Submit bid sesudah tender Awarded harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('TENDER_NOT_OPEN', $e->getMessage());
        }

        $this->assertSame(1, TenderBid::query()->count());
    }

    public function test_filament_create_tender_submit_persists_tender_and_participant(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['contract.tenders.view', 'contract.tenders.create']);
        $this->actingAs($actor);
        $this->get('/admin/tenders/create')->assertOk();

        Livewire::test(CreateTender::class)
            ->fillForm([
                'code' => 'TND001', 'title' => 'Gedung Contoh',
                'client_id' => $client->id, 'currency_code' => 'IDR',
                'estimated_value' => '1000000000.00', 'submission_deadline' => '2026-01-31',
                'participants' => [[
                    'participant_name' => 'PT Menang Jaya',
                    'contact_name' => 'Budi',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('tenders', [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'TND001', 'title' => 'Gedung Contoh', 'status' => 'Open',
        ]);
        $this->assertDatabaseHas('tender_participants', [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'participant_name' => 'PT Menang Jaya',
        ]);
    }

    public function test_filament_create_tender_bid_submit_persists_bid_via_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['contract.tenders.view', 'contract.tenders.create']);
        $this->actingAs($actor);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);
        $tender = $service->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TNDBID',
            'title' => 'Gedung Bid', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Bidder'], $actor);

        $this->get('/admin/tender-bids/create')->assertOk();

        Livewire::test(CreateTenderBid::class)
            ->fillForm([
                'participant_id' => $participant->id,
                'amount' => '950000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('tender_bids', [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'tender_id' => $tender->id, 'participant_id' => $participant->id,
            'amount' => '950000000.00', 'currency_code' => 'IDR', 'is_winner' => false,
        ]);
    }

    public function test_filament_create_tender_clarification_submit_persists_clarification_via_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['contract.tenders.view', 'contract.tenders.create']);
        $this->actingAs($actor);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);
        $tender = $service->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TNDCLR',
            'title' => 'Gedung Klarifikasi', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);

        $this->get('/admin/tender-clarifications/create')->assertOk();

        Livewire::test(CreateTenderClarification::class)
            ->fillForm([
                'tender_id' => $tender->id,
                'question' => 'Apakah termasuk fondasi?',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('tender_clarifications', [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'tender_id' => $tender->id, 'question' => 'Apakah termasuk fondasi?',
            'status' => 'Open',
        ]);
    }

    public function test_filament_award_table_action_creates_project_and_contract(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $pm = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo(['contract.tenders.view', 'contract.tenders.update']);
        $this->actingAs($actor);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);
        $tender = $service->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TNDACT',
            'title' => 'Gedung Aksi', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Aksi'], $actor);
        $bid = $service->submitBid($participant->id, [
            'amount' => '750000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
        ], $actor);

        $this->get('/admin/tenders')->assertOk();

        Livewire::test(ListTenders::class)
            ->callTableAction('award', $tender, [
                'winning_bid_id' => $bid->id,
                'project_manager_id' => $pm->id,
                'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
                'retention_percent' => '5.00',
            ]);

        $this->assertSame('Awarded', $tender->fresh()->status);
        $this->assertDatabaseHas('projects', [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TNDACT',
        ]);
        $this->assertDatabaseHas('contracts', [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'tender_id' => $tender->id, 'value' => '750000000.00', 'status' => 'Active',
        ]);
    }

    public function test_create_tender_with_archived_client_is_rejected(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $client->delete();
        $actor = User::factory()->create(['company_id' => $company->id]);

        try {
            app(TenderService::class)->create([
                'company_id' => $company->id, 'code' => 'TNDARC',
                'title' => 'Client Arsip', 'client_id' => $client->id, 'currency_code' => 'IDR',
            ], $actor);
            $this->fail('Create tender dengan client terarsip harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('TENDER_CLIENT_OUT_OF_SCOPE', $e->getMessage());
        }

        $this->assertSame(0, Tender::query()->count());
    }

    public function test_award_with_archived_tender_client_is_rejected_before_numbering(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $pm = User::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);

        $tender = $service->create([
            'company_id' => $company->id, 'code' => 'TNDAWR',
            'title' => 'Client Diarsipkan', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Uji'], $actor);
        $bid = $service->submitBid($participant->id, [
            'amount' => '1000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
        ], $actor);
        $client->delete();
        $numbersBefore = IssuedDocumentNumber::query()->count();

        try {
            $service->award($tender->id, $bid->id, [
                'project_manager_id' => $pm->id,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-31',
                'retention_percent' => '5.00',
            ], $actor);
            $this->fail('Award dengan client tender terarsip harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_CLIENT_OUT_OF_SCOPE', $e->getMessage());
        }

        $this->assertSame($numbersBefore, IssuedDocumentNumber::query()->count());
        $this->assertSame(0, Project::query()->count());
        $this->assertSame(0, Contract::query()->count());
        $this->assertSame('Open', $tender->fresh()->status);
    }

    public function test_award_with_inactive_project_manager_is_rejected_before_numbering(): void
    {
        $company = Company::factory()->create();
        $client = Client::factory()->create(['company_id' => $company->id]);
        $inactivePm = User::factory()->create(['company_id' => $company->id, 'is_active' => false]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $this->useCompanyContext($actor);
        $service = app(TenderService::class);

        $tender = $service->create([
            'company_id' => $company->id, 'code' => 'TNDINA',
            'title' => 'PM Nonaktif', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $actor);
        $participant = $service->addParticipant($tender->id, ['participant_name' => 'PT Uji'], $actor);
        $bid = $service->submitBid($participant->id, [
            'amount' => '1000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-10',
        ], $actor);
        $numbersBefore = IssuedDocumentNumber::query()->count();

        try {
            $service->award($tender->id, $bid->id, [
                'project_manager_id' => $inactivePm->id,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-31',
                'retention_percent' => '5.00',
            ], $actor);
            $this->fail('Award dengan PM nonaktif harus ditolak.');
        } catch (\DomainException $e) {
            $this->assertSame('PROJECT_MANAGER_OUT_OF_SCOPE', $e->getMessage());
        }

        $this->assertSame($numbersBefore, IssuedDocumentNumber::query()->count());
        $this->assertSame(0, Project::query()->count());
        $this->assertSame('Open', $tender->fresh()->status);
    }
}
