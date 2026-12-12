<?php

namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\Pages\CreateContractAmendment;
use App\Domains\Contract\Filament\Resources\Pages\ListContractAmendments;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Services\ContractAmendmentService;
use App\Domains\Contract\Services\ContractService;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Master\Support\PermissionCatalog;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ContractAmendmentVoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_vo_approval_does_not_change_source_revision_or_its_curve_points(): void
    {
        [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
        $numberBefore = $source->revision_number;
        $weightsBefore = [
            $itemA->id => bcadd($itemA->fresh()->weight_percent, '0', 4),
            $itemB->id => bcadd($itemB->fresh()->weight_percent, '0', 4),
        ];
        $curveBefore = ScheduleCurvePoint::query()->where('rab_revision_id', $source->id)
            ->orderBy('curve_date')->pluck('cumulative_weight_percent')->map(fn ($v) => bcadd($v, '0', 6))->all();

        $amendments = app(ContractAmendmentService::class);
        $amendment = $amendments->createFromVariation($contract->id, $source->id, [
            'title' => 'VO penambahan volume A',
            'reason' => 'Perubahan desain owner.',
            'effective_date' => '2026-03-01',
        ], $actor);

        $this->assertSame('Draft', $amendment->status);
        $this->assertMatchesRegularExpression('/-AMENDMENT-\d{4}-000001$/', $amendment->number);
        $copy = $amendment->rabRevision;
        $this->assertSame($numberBefore + 1, $copy->revision_number);
        $this->assertSame('Draft', $copy->status);
        $this->assertSame(2, $copy->items()->count());

        // Ubah HANYA salinan: volume item A 6 -> 8 (amount 600.000 -> 800.000).
        $copyItemA = $copy->items()->where('code', 'A')->first();
        app(RabRevisionService::class)->updateItem($copyItemA->id, ['volume' => '8.0000'], $actor);

        $request = $amendments->submitForApproval($amendment->id, $actor);
        app(ApprovalService::class)->approve($request->id, $pm->id);
        app(ApprovalService::class)->approve($request->id, $direksi->id);

        $this->assertSame('Approved', $copy->fresh()->status);
        $this->assertSame('Approved', $amendment->fresh()->status);
        // Delta dihitung saat approve: (800.000 + 400.000) - (600.000 + 400.000).
        $this->assertSame('200000.00', bcadd($amendment->fresh()->change_amount, '0', 2));
        // Nilai kontrak asal tidak berubah; nilai terkini diturunkan.
        $this->assertSame('1000000.00', bcadd($contract->fresh()->value, '0', 2));
        $this->assertSame('1200000.00', $contract->fresh()->currentValue());

        // Sumber dan snapshot kurvanya persis seperti sebelum VO.
        $this->assertSame('Superseded', $source->fresh()->status);
        $this->assertSame($weightsBefore[$itemA->id], bcadd($itemA->fresh()->weight_percent, '0', 4));
        $this->assertSame($weightsBefore[$itemB->id], bcadd($itemB->fresh()->weight_percent, '0', 4));
        $this->assertSame('6.0000', bcadd($itemA->fresh()->volume, '0', 4));
        $curveAfter = ScheduleCurvePoint::query()->where('rab_revision_id', $source->id)
            ->orderBy('curve_date')->pluck('cumulative_weight_percent')->map(fn ($v) => bcadd($v, '0', 6))->all();
        $this->assertSame($curveBefore, $curveAfter);
        $this->assertSame(0, ScheduleCurvePoint::query()->where('rab_revision_id', $copy->id)->count());

        // Transisi amendment tepat satu baris audit approved (ruling audit).
        $this->assertSame(1, $this->amendmentAuditCount($amendment->id, 'approved'));
        $this->assertSame(0, $this->amendmentAuditCount($amendment->id, 'updated'));
    }

    public function test_vo_rejection_mirrors_to_amendment_without_touching_source(): void
    {
        [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
        $amendments = app(ContractAmendmentService::class);
        $amendment = $amendments->createFromVariation($contract->id, $source->id, [
            'title' => 'VO ditolak', 'reason' => 'Uji penolakan.',
        ], $actor);

        $request = $amendments->submitForApproval($amendment->id, $actor);
        app(ApprovalService::class)->reject($request->id, $pm->id, 'Bukti perubahan belum ada.');

        $this->assertSame('Rejected', $amendment->fresh()->status);
        $this->assertSame('Rejected', $amendment->rabRevision->fresh()->status);
        $this->assertSame('Approved', $source->fresh()->status);
        $this->assertSame('1000000.00', $contract->fresh()->currentValue());
        $this->assertSame(1, $this->amendmentAuditCount($amendment->id, 'rejected'));
        $this->assertSame(0, $this->amendmentAuditCount($amendment->id, 'approved'));
    }

    public function test_rejected_vo_revision_resubmitted_through_amendment_mirrors_same_amendment_row(): void
    {
        [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
        $amendments = app(ContractAmendmentService::class);
        $amendment = $amendments->createFromVariation($contract->id, $source->id, [
            'title' => 'VO diajukan ulang', 'reason' => 'Uji resubmit.',
        ], $actor);
        $copy = $amendment->rabRevision;

        $request = $amendments->submitForApproval($amendment->id, $actor);
        app(ApprovalService::class)->reject($request->id, $pm->id, 'Bukti belum lengkap.');
        $this->assertSame('Rejected', $amendment->fresh()->status);

        // Ruling C-04: revisi salinan Rejected diajukan ulang lewat
        // jalur yang sama (amendment -> RabRevisionService::submit),
        // dan mirror memperbarui baris amendment yang SAMA.
        $request2 = $amendments->submitForApproval($amendment->id, $actor);
        app(ApprovalService::class)->approve($request2->id, $pm->id);
        app(ApprovalService::class)->approve($request2->id, $direksi->id);

        $this->assertSame(1, ContractAmendment::query()->where('rab_revision_id', $copy->id)->count());
        $this->assertSame('Approved', $amendment->fresh()->status);
        // Item salinan tak berubah: delta dihitung ulang = 0.
        $this->assertSame('0.00', bcadd($amendment->fresh()->change_amount, '0', 2));
        $this->assertSame('1000000.00', $contract->fresh()->currentValue());
        $this->assertSame('Superseded', $source->fresh()->status);
        $this->assertSame(1, $this->amendmentAuditCount($amendment->id, 'approved'));
        $this->assertSame(1, $this->amendmentAuditCount($amendment->id, 'rejected'));
    }

    public function test_create_from_variation_with_unapproved_source_burns_no_amendment_number(): void
    {
        [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
        $draft = app(RabRevisionService::class)->createDraft($contract->project_id, 'Masih draft', $actor);
        $numbersBefore = IssuedDocumentNumber::query()->count();

        try {
            app(ContractAmendmentService::class)->createFromVariation($contract->id, $draft->id, [
                'title' => 'VO dari draft', 'reason' => 'Tidak sah.',
            ], $actor);
            $this->fail('Sumber belum Approved harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_REVISION_NOT_APPROVED', $e->getMessage());
        }

        // Validasi lengkap sebelum alokasi nomor (P-12).
        $this->assertSame($numbersBefore, IssuedDocumentNumber::query()->count());
        $this->assertSame(0, ContractAmendment::query()->count());
    }

    public function test_livewire_submit_create_contract_amendment_persists_draft_amendment_and_copy(): void
    {
        [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
        $actor->givePermissionTo(['contract.amendments.view', 'contract.amendments.create']);
        $this->actingAs($actor);
        $this->get('/admin/contract-amendments/create')->assertOk();

        Livewire::test(CreateContractAmendment::class)
            ->fillForm([
                'contract_id' => $contract->id,
                'source_rab_revision_id' => $source->id,
                'title' => 'VO lewat form',
                'reason' => 'Perubahan desain owner.',
                'effective_date' => '2026-03-01',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $amendment = ContractAmendment::query()
            ->where('contract_id', $contract->id)
            ->where('source_rab_revision_id', $source->id)
            ->sole();
        $this->assertSame('Draft', $amendment->status);
        $this->assertSame('VO lewat form', $amendment->title);
        $this->assertNotNull($amendment->rab_revision_id);
        $copy = $amendment->rabRevision;
        $this->assertSame('Draft', $copy->status);
        $this->assertSame($source->revision_number + 1, $copy->revision_number);
        $this->assertSame(2, $copy->items()->count());
    }

    public function test_create_from_variation_on_closed_project_is_rejected_without_burning_number(): void
    {
        [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
        $numbersBefore = IssuedDocumentNumber::query()->count();
        Project::query()->whereKey($contract->project_id)->update(['status' => Project::STATUS_CLOSED]);

        try {
            app(ContractAmendmentService::class)->createFromVariation($contract->id, $source->id, [
                'title' => 'VO di proyek tutup', 'reason' => 'Tidak sah.',
            ], $actor);
            $this->fail('Create VO pada proyek Closed harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertSame($numbersBefore, IssuedDocumentNumber::query()->count());
        $this->assertSame(0, ContractAmendment::query()->count());
    }

    public function test_draft_amendment_has_no_delete_surface_and_copy_revision_survives(): void
    {
        [$contract, $source, $itemA, $itemB, $actor, $pm, $direksi] = $this->approvedSourceWithCurve();
        $amendment = app(ContractAmendmentService::class)->createFromVariation($contract->id, $source->id, [
            'title' => 'VO tak terhapus', 'reason' => 'Uji permukaan hapus.',
        ], $actor);
        $this->assertSame('Draft', $amendment->status);
        $copyId = (int) $amendment->rab_revision_id;
        $actor->givePermissionTo(['contract.amendments.view', 'contract.amendments.create']);

        // Permission delete dicabut dari katalog (tidak ada permission yatim).
        $this->assertNotContains('contract.amendments.delete', PermissionCatalog::all());
        // Ability delete selalu false, termasuk bagi aktor berpermission amendment.
        $this->assertFalse($actor->can('delete', $amendment));

        $this->actingAs($actor);
        Livewire::test(ListContractAmendments::class)
            ->assertTableActionDoesNotExist('delete');

        // Amendment Draft tetap ada beserta salinan revisinya.
        $this->assertSame(1, ContractAmendment::query()->count());
        $this->assertNotNull(ContractAmendment::query()->find($amendment->id));
        $copy = $amendment->rabRevision()->sole();
        $this->assertSame($copyId, (int) $copy->id);
        $this->assertSame('Draft', $copy->status);
        $this->assertSame(2, $copy->items()->count());
    }

    /**
     * Fixture brief: proyek IDR + kontrak 1000000.00, revisi Approved
     * berisi item A (6x100000, bobot 60.0000) dan B (4x100000, 40.0000)
     * lewat service + approval penuh, dua task teralokasi penuh dan
     * kurva sumber sudah di-generate seperti Task 10.
     *
     * @return array{0: Contract, 1: RabRevision, 2: mixed, 3: mixed, 4: User, 5: User, 6: User}
     */
    private function approvedSourceWithCurve(): array
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'currency_code' => 'IDR',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $actor = User::factory()->create(['company_id' => $company->id]);
        $actor->assignRole('Pelaksanaan/Site');
        $pm = User::factory()->create(['company_id' => $company->id]);
        $pm->assignRole('Project Manager');
        $direksi = User::factory()->create(['company_id' => $company->id]);
        $direksi->assignRole('Direksi');
        $this->useCompanyContext($actor);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        $contract = app(ContractService::class)->create([
            'project_id' => $project->id,
            'value' => '1000000.00',
            'retention_percent' => '0.00',
        ], $actor);

        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB sumber VO', $actor, $contract->id);
        $itemA = $rab->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '6.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $itemB = $rab->addItem($revision->id, [
            'code' => 'B', 'name' => 'Item B', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $actor);
        $this->assertSame('60.0000', bcadd($itemA->fresh()->weight_percent, '0', 4));
        $this->assertSame('40.0000', bcadd($itemB->fresh()->weight_percent, '0', 4));

        $request = $rab->submitForApproval($revision->id, $actor);
        app(ApprovalService::class)->approve($request->id, $pm->id);
        app(ApprovalService::class)->approve($request->id, $direksi->id, 'disetujui');
        $this->assertSame('Approved', $revision->fresh()->status);

        $schedule = app(ScheduleService::class);
        $task1 = $schedule->createTask($project->id, [
            'code' => 'T1', 'name' => 'T1', 'rab_revision_id' => $revision->id,
            'planned_start_date' => '2026-01-01', 'planned_end_date' => '2026-01-10',
        ], $actor);
        $task2 = $schedule->createTask($project->id, [
            'code' => 'T2', 'name' => 'T2', 'rab_revision_id' => $revision->id,
            'planned_start_date' => '2026-01-06', 'planned_end_date' => '2026-01-15',
        ], $actor);

        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($task1->id, $itemA->id, '60.0000', $actor);
        $curve->addAllocation($task2->id, $itemB->id, '40.0000', $actor);
        $curve->generateForRevision($revision->id, $actor);

        return [$contract->fresh(), $revision->fresh(), $itemA->fresh(), $itemB->fresh(), $actor, $pm, $direksi];
    }

    private function amendmentAuditCount(int $amendmentId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', ContractAmendment::class)
            ->where('auditable_id', $amendmentId)
            ->where('event', $event)
            ->count();
    }
}
