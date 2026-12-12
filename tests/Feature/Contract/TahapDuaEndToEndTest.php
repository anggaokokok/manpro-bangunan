<?php

namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\ProjectResource;
use App\Domains\Contract\Services\ContractAmendmentService;
use App\Domains\Contract\Services\TenderService;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Engineering\Services\CpmService;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Master\Models\AhspLine;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Master\Models\WorkItemCategory;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bukti kriteria selesai Tahap 2 (spec §12) pada satu proyek contoh:
 * tender melahirkan Project+Contract, RAB approved terversi dari
 * AHSP+manual, jadwal menghasilkan CPM dan kurva-S mencapai 100%,
 * shop drawing lolos gate, VO tanpa menyentuh baseline lama, dan
 * penolakan akses lintas cabang.
 */
class TahapDuaEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_tahap2_criteria_end_to_end_on_example_project(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'CLI-01']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
        $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
        $pm = $this->user('Project Manager', $company->id, $branch->id);
        $direksi = $this->user('Direksi', $company->id, null);
        $outsider = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
        $this->useCompanyContext($site);
        Storage::fake('s3');
        foreach (['rab_revision', 'shop_drawing'] as $key) {
            app(ApprovalConfigService::class)->seedDefault($key, $company->id, [
                ['role' => 'Project Manager', 'label' => 'Project Manager'],
                ['role' => 'Direksi', 'label' => 'Direksi'],
            ]);
        }

        // (1) Tender -> pemenang -> Project + Contract lahir (alur 1, spec §9.1).
        $tenders = app(TenderService::class);
        $tender = $tenders->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'TND001',
            'title' => 'Gedung Contoh', 'client_id' => $client->id, 'currency_code' => 'IDR',
        ], $site);
        $participant = $tenders->addParticipant($tender->id, ['participant_name' => 'PT Menang Jaya'], $site);
        $bid = $tenders->submitBid($participant->id, [
            'amount' => '1000000000.00', 'currency_code' => 'IDR', 'submitted_at' => '2026-01-12',
        ], $site);
        $contract = $tenders->award($tender->id, $bid->id, [
            'project_manager_id' => $pm->id, 'start_date' => '2026-02-01', 'end_date' => '2027-01-31',
            'retention_percent' => '5.00',
        ], $site);
        $project = $contract->project;
        $this->assertSame('KNS-JKT-TND001-CONTRACT-2026-000001', $contract->number);
        $this->assertNotNull($project);
        $this->assertSame($project->id, (int) $contract->project_id);

        // (2) RAB awal dari template AHSP + item manual berflag shop drawing,
        //     disetujui dua langkah dan membeku (alur 2, spec §9.2).
        $category = WorkItemCategory::factory()->create(['company_id' => $company->id]);
        $workItem = WorkItem::factory()->create([
            'company_id' => $company->id, 'unit_id' => $unit->id, 'category_id' => $category->id,
            'name' => 'Pekerjaan beton', 'currency_code' => 'IDR',
        ]);
        AhspLine::factory()->create(['work_item_id' => $workItem->id, 'name' => 'Semen', 'coefficient' => '1.0000', 'unit_id' => $unit->id, 'unit_price' => '60000.00']);
        $rab = app(RabRevisionService::class);
        $revision = $rab->createDraft($project->id, 'RAB awal', $site, $contract->id);
        $itemA = $rab->addItemFromWorkItem($revision->id, $workItem->id, ['code' => 'A', 'volume' => '10.0000'], $site);
        $this->assertSame('60000.00', $itemA->unit_price); // AHSP final-normalized: 1 × 60000; amount = 10 × 60000 = 600.000 (bobot 60%)
        $itemB = $rab->addItem($revision->id, [
            'code' => 'B', 'name' => 'Pekerjaan gambar wajib', 'unit_id' => $unit->id,
            'volume' => '4.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
            'requires_shop_drawing' => true,
        ], $site);
        $request = $rab->submitForApproval($revision->id, $site);
        app(ApprovalService::class)->approve($request->id, $pm->id);
        app(ApprovalService::class)->approve($request->id, $direksi->id);
        $this->assertSame('Approved', $revision->fresh()->status);
        $this->assertSame('60.0000', bcadd($itemA->fresh()->weight_percent, '0', 4));

        // (3) Jadwal + CPM jalur kritis persis sebelum VO menyentuh apa pun.
        $schedule = app(ScheduleService::class);
        $t1 = $schedule->createTask($project->id, [
            'code' => 'T1', 'name' => 'Struktur', 'planned_start_date' => '2026-02-01', 'planned_end_date' => '2026-02-28',
            'rab_revision_id' => $revision->id,
        ], $site);
        $t2 = $schedule->createTask($project->id, [
            'code' => 'T2', 'name' => 'Arsitektur', 'planned_start_date' => '2026-03-01', 'planned_end_date' => '2026-03-14',
            'rab_revision_id' => $revision->id,
        ], $site);
        $schedule->addDependency($t2->id, $t1->id, 'FS', 0, $site);
        $cpm = app(CpmService::class)->calculate($project->id, $revision->id);
        $this->assertSame([$t1->id, $t2->id], $cpm->criticalPathTaskIds);
        $this->assertSame('2026-03-14', $cpm->projectFinishDate);

        // (4) Kurva-S rencana snapshot revisi ini mencapai persis 100%.
        $curve = app(ScheduleCurveService::class);
        $curve->addAllocation($t1->id, $itemA->id, $itemA->fresh()->weight_percent, $site);
        $curve->addAllocation($t2->id, $itemB->id, $itemB->fresh()->weight_percent, $site);
        $points = $curve->generateForRevision($revision->id, $site);
        $this->assertSame('100.000000', bcadd($points->last()->cumulative_weight_percent, '0', 6));
        // Titik kurva dari tanggal rencana task kritis: mulai di awal T1
        // dan berakhir persis pada tanggal selesai CPM (akhir T2).
        $this->assertSame('2026-02-01', $points->first()->curve_date->format('Y-m-d'));
        $this->assertSame('2026-03-14', $points->last()->curve_date->format('Y-m-d'));
        $this->assertSame($cpm->projectFinishDate, $points->last()->curve_date->format('Y-m-d'));
        // curveForRevision read-only C-06: pemanggil mengotorisasi aktor
        // dalam scope proyek SEBELUM membaca, bukan service yang beraktor.
        $site->givePermissionTo('contract.projects.view');
        $this->assertTrue($site->can('view', $project));
        $storedPoints = $curve->curveForRevision($revision->id);
        $this->assertSame('100.000000', bcadd($storedPoints->last()->cumulative_weight_percent, '0', 6));

        // (5) Shop drawing item B diajukan dan disetujui lewat ApprovalService;
        //     sebelum approve gate menolak (penegakan penuh progres = Tahap 5).
        $drawings = app(ShopDrawingService::class);
        $this->assertFalse($drawings->gateAllowsWork($itemB->id));
        $drawing = $drawings->submitForApproval(
            $itemB->id, UploadedFile::fake()->create('shop.pdf', 200, 'application/pdf'), $site, 'Engineering',
        );
        $drawingRequest = ApprovalRequest::query()->where('subject_id', $drawing->id)
            ->where('subject_key', 'shop_drawing')->first();
        app(ApprovalService::class)->approve($drawingRequest->id, $pm->id);
        app(ApprovalService::class)->approve($drawingRequest->id, $direksi->id);
        $this->assertTrue($drawings->gateAllowsWork($itemB->id));

        // (6) VO: salinan revisi diubah dan disetujui; baseline lama utuh.
        $curveBefore = ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count();
        $amendment = app(ContractAmendmentService::class)->createFromVariation($contract->id, $revision->id, [
            'title' => 'VO tambah volume B', 'reason' => 'Perubahan desain owner.',
        ], $site);
        $voRequest = app(ContractAmendmentService::class)->submitForApproval($amendment->id, $site);
        app(ApprovalService::class)->approve($voRequest->id, $pm->id);
        app(ApprovalService::class)->approve($voRequest->id, $direksi->id);
        $this->assertSame('Superseded', $revision->fresh()->status);
        $this->assertSame('Approved', $amendment->fresh()->status);
        $this->assertSame('0.00', bcadd($amendment->fresh()->change_amount, '0', 2));
        $this->assertSame($curveBefore, ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->count());

        // (7) Tanpa hak lintas cabang: outsider cabang B tidak dapat membaca
        //     proyek cabang JKT (baca lenient tidak menembus cabang lain).
        //     Penolakan terjadi di lapisan policy/pemanggil ini, sebelum
        //     pembacaan read-only seperti curveForRevision dilakukan.
        $outsider->givePermissionTo('contract.projects.view');
        $this->assertFalse($outsider->can('view', $project));
        $this->actingAs($outsider);
        $this->assertSame([], ProjectResource::getEloquentQuery()
            ->whereKey($project->id)->pluck('code')->all());
    }

    private function user(string $role, ?int $companyId, ?int $branchId): User
    {
        $user = User::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
