<?php

namespace Tests\Feature\Quality;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Quality\Filament\Resources\Pages\CreateNonConformance;
use App\Domains\Quality\Filament\Resources\Pages\ListNonConformances;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Services\NonConformanceService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class NonConformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_allocates_ncr_number_after_validation_and_close_requires_corrective_action(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $failedLab = $this->labTest($company, $branch, $project, $item, LabTest::RESULT_FAIL);
        $service = app(NonConformanceService::class);
        $payload = [
            'rab_item_id' => $item->id,
            'reported_date' => '2026-03-10',
            'description' => 'Mutu pemadatan di bawah spesifikasi.',
            'lab_test_id' => $failedLab->id,
        ];

        // Periode Closed menolak create SEBELUM alokasi nomor: create
        // valid berikutnya tetap sequence 000001 (nomor tak terbakar).
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);
        $this->assertDomainCode(
            fn () => $service->create($payload, $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame(0, NonConformance::query()->count());

        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $ncr = $service->create($payload, $actor);

        $this->assertSame('KNS-JKT-PRJ001-NCR-2026-000001', $ncr->number);
        $this->assertSame('Open', $ncr->status);
        $this->assertSame((int) $actor->id, (int) $ncr->opened_by);
        $this->assertSame((int) $failedLab->id, (int) $ncr->lab_test_id);
        $this->assertTrue($service->hasOpenForEntry($entry));

        // corrective_action kosong sesudah trim ditolak field-level dan
        // tidak mengubah status/audit record.
        $this->assertValidationField(
            fn () => $service->close($ncr->id, [
                'corrective_action' => '  ', 'closed_date' => '2026-03-12',
            ], $actor),
            'corrective_action',
        );
        $this->assertSame('Open', $ncr->fresh()->status);
        $this->assertSame(0, $this->ncrAuditCount($ncr->id, 'closed'));
    }

    public function test_close_posts_closed_date_and_is_terminal(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(NonConformanceService::class);
        $ncr = $service->create([
            'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
            'description' => 'Pemadatan ulang diperlukan.',
        ], $actor);

        $closed = $service->close($ncr->id, [
            'corrective_action' => '  Dipadatkan ulang dan diuji ulang.  ',
            'closed_date' => '2026-03-12',
            'closure_notes' => 'Disetujui QC.',
        ], $actor);

        $this->assertSame('Closed', $closed->status);
        $this->assertSame('Dipadatkan ulang dan diuji ulang.', $closed->corrective_action);
        $this->assertSame('2026-03-12', $closed->closed_date->toDateString());
        $this->assertSame((int) $actor->id, (int) $closed->closed_by);
        $this->assertNotNull($closed->closed_at);
        $this->assertSame('Disetujui QC.', $closed->closure_notes);
        $this->assertSame(1, $this->ncrAuditCount($ncr->id, 'closed'));
        $this->assertSame(0, $this->ncrAuditCount($ncr->id, 'updated'));
        $this->assertFalse($service->hasOpenForEntry($entry));

        // Tutup kedua ditolak: status terminal.
        $this->assertDomainCode(
            fn () => $service->close($ncr->id, [
                'corrective_action' => 'Ulangi.', 'closed_date' => '2026-03-13',
            ], $actor),
            'NONCONFORMANCE_NOT_OPEN',
        );

        // closed_date pada periode Closed ditolak dan record tetap Open.
        $ncr2 = $service->create([
            'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
            'description' => 'NCR kedua.',
        ], $actor);
        // closed_date parse ketat: eksponen numerik ditolak field-level.
        $this->assertValidationField(
            fn () => $service->close($ncr2->id, [
                'corrective_action' => 'Tindakan koreksi.', 'closed_date' => '2.026e3',
            ], $actor),
            'closed_date',
        );
        $this->setPeriodStatus($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);
        $this->assertDomainCode(
            fn () => $service->close($ncr2->id, [
                'corrective_action' => 'Tindakan koreksi.', 'closed_date' => '2026-03-12',
            ], $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame('Open', $ncr2->fresh()->status);
        $this->assertNull($ncr2->fresh()->closed_date);
        $this->assertSame(0, $this->ncrAuditCount($ncr2->id, 'closed'));
    }

    public function test_ncr_sources_must_match_item_but_both_may_be_empty(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $otherItem = $this->rabItem($company, $branch, $project);
        $entryOfOtherItem = $this->progressEntry($company, $branch, $project, $actor, $otherItem);
        $labOfOtherItem = $this->labTest($company, $branch, $project, $otherItem);
        $inspectionOfOtherItem = $this->inspection($company, $branch, $project, $otherItem);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(NonConformanceService::class);

        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
                'description' => 'Mutu kurang.', 'lab_test_id' => $labOfOtherItem->id,
            ], $actor),
            'NONCONFORMANCE_SOURCE_MISMATCH',
        );
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
                'description' => 'Mutu kurang.', 'quality_inspection_id' => $inspectionOfOtherItem->id,
            ], $actor),
            'NONCONFORMANCE_SOURCE_MISMATCH',
        );
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
                'description' => 'Mutu kurang.', 'progress_entry_id' => $entryOfOtherItem->id,
            ], $actor),
            'NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH',
        );

        $trashedLab = $this->labTest($company, $branch, $project, $item);
        $trashedLab->delete();
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
                'description' => 'Mutu kurang.', 'lab_test_id' => $trashedLab->id,
            ], $actor),
            'NONCONFORMANCE_SOURCE_MISMATCH',
        );

        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'reported_date' => '10/03/2026',
                'description' => 'Mutu kurang.',
            ], $actor),
            'reported_date',
        );
        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
                'description' => '   ',
            ], $actor),
            'description',
        );

        // Kedua sumber boleh kosong bersamaan (observasi manual QC) dan
        // item tak berflag tetap sah (gate C-1 dibaca Task 4, bukan di sini).
        $unflagged = $this->rabItem($company, $branch, $project, false);
        $ncr = $service->create([
            'rab_item_id' => $unflagged->id, 'reported_date' => '2026-03-10',
            'description' => 'Observasi manual QC.',
        ], $actor);
        $this->assertSame('Open', $ncr->status);
        $this->assertNull($ncr->lab_test_id);
        $this->assertNull($ncr->quality_inspection_id);

        // Item terarsip ditolak.
        $archived = $this->rabItem($company, $branch, $project);
        $archived->delete();
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $archived->id, 'reported_date' => '2026-03-10',
                'description' => 'Mutu kurang.',
            ], $actor),
            'NONCONFORMANCE_RAB_ITEM_NOT_USABLE',
        );
    }

    public function test_create_rejects_closed_project_and_out_of_scope_actor(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(NonConformanceService::class);
        $payload = [
            'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
            'description' => 'Mutu kurang.',
        ];

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(fn () => $service->create($payload, $actor), 'PROJECT_CLOSED');
        $project->forceFill(['status' => Project::STATUS_ACTIVE])->saveQuietly();

        $outsider = User::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);
        try {
            $service->create($payload, $outsider);
            $this->fail('Harus melempar AuthorizationException untuk aktor di luar scope.');
        } catch (AuthorizationException) {
            $this->assertSame(0, NonConformance::query()->count());
        }

        // Kedua penolakan terjadi sebelum alokasi: sequence tetap 000001.
        $ncr = $service->create($payload, $actor);
        $this->assertSame('KNS-JKT-PRJ001-NCR-2026-000001', $ncr->number);
    }

    public function test_has_open_for_entry_covering_rules(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        // Item TANPA flag: pin C-1 — hasOpenForEntry tidak boleh
        // mensyaratkan flag lab/QC apa pun.
        $item = $this->rabItem($company, $branch, $project, false);
        $entryA = $this->progressEntry($company, $branch, $project, $actor, $item);
        $entryB = $this->progressEntry($company, $branch, $project, $actor, $item);
        $otherItem = $this->rabItem($company, $branch, $project);
        $entryOther = $this->progressEntry($company, $branch, $project, $actor, $otherItem);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(NonConformanceService::class);

        // NCR level-item (progress_entry_id null) menjangkau semua entry
        // item — tanpa syarat flag (ruling C-1, pin untuk Task 4).
        $levelItem = $service->create([
            'rab_item_id' => $item->id, 'reported_date' => '2026-03-10',
            'description' => 'NCR level item.',
        ], $actor);
        $this->assertTrue($service->hasOpenForEntry($entryA));
        $this->assertTrue($service->hasOpenForEntry($entryB));
        $this->assertFalse($service->hasOpenForEntry($entryOther));

        $service->close($levelItem->id, [
            'corrective_action' => 'Diperbaiki.', 'closed_date' => '2026-03-12',
        ], $actor);
        $this->assertFalse($service->hasOpenForEntry($entryA));
        $this->assertFalse($service->hasOpenForEntry($entryB));

        // NCR tertaut satu entry hanya menjangkau entry itu.
        $forEntryA = $service->create([
            'rab_item_id' => $item->id, 'progress_entry_id' => $entryA->id,
            'reported_date' => '2026-03-10', 'description' => 'NCR khusus entry A.',
        ], $actor);
        $this->assertTrue($service->hasOpenForEntry($entryA));
        $this->assertFalse($service->hasOpenForEntry($entryB));

        // Record terarsip tidak menjangkau apa pun.
        $forEntryA->delete();
        $this->assertFalse($service->hasOpenForEntry($entryA));
    }

    public function test_filament_create_and_close_action_go_through_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $lab = $this->labTest($company, $branch, $project, $item);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'quality.non-conformances.view', 'quality.non-conformances.create',
            'quality.non-conformances.update',
        ]);
        $this->actingAs($actor);

        Livewire::test(CreateNonConformance::class)
            ->fillForm([
                'rab_item_id' => $item->id,
                'lab_test_id' => $lab->id,
                'reported_date' => '2026-03-10',
                'description' => 'Mutu pemadatan di bawah spesifikasi.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $ncr = NonConformance::query()->sole();
        $this->assertSame('KNS-JKT-PRJ001-NCR-2026-000001', $ncr->number);
        $this->assertSame('Open', $ncr->status);
        $this->assertSame((int) $lab->id, (int) $ncr->lab_test_id);

        Livewire::test(ListNonConformances::class)
            ->callTableAction('close', $ncr, data: [
                'corrective_action' => 'Dipadatkan ulang.',
                'closed_date' => '2026-03-12',
                'closure_notes' => 'Terverifikasi QC.',
            ])
            ->assertHasNoTableActionErrors();

        $fresh = $ncr->fresh();
        $this->assertSame('Closed', $fresh->status);
        $this->assertSame('Dipadatkan ulang.', $fresh->corrective_action);
        $this->assertSame('2026-03-12', $fresh->closed_date->toDateString());
    }

    private function assertDomainCode(callable $callback, string $code): void
    {
        try {
            $callback();
            $this->fail("Harus melempar DomainException {$code}.");
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function assertValidationField(callable $callback, string $field): void
    {
        try {
            $callback();
            $this->fail("Harus melempar ValidationException field {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function ncrAuditCount(int $nonConformanceId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', NonConformance::class)
            ->where('auditable_id', $nonConformanceId)
            ->where('event', $event)
            ->count();
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);

        return [$company, $branch, $project, $actor];
    }

    private function rabItem(Company $company, Branch $branch, Project $project, bool $requiresLab = true): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000', 'requires_lab_test' => $requiresLab,
        ]);
    }

    private function progressEntry(
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        RabItem $item,
    ): ProgressEntry {
        $report = DailyReport::query()
            ->where('project_id', $project->id)
            ->whereDate('report_date', '2026-03-05')
            ->first()
            ?? DailyReport::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'reported_by' => $actor->id,
                'report_date' => '2026-03-05',
            ]);

        return ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_DRAFT, 'period_volume' => '10.0000',
            'progress_date' => '2026-03-05',
        ]);
    }

    private function labTest(
        Company $company,
        Branch $branch,
        Project $project,
        RabItem $item,
        ?string $result = null,
    ): LabTest {
        return LabTest::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_item_id' => $item->id,
            'status' => $result !== null ? LabTest::STATUS_RECORDED : LabTest::STATUS_DRAFT,
            'result_status' => $result,
        ]);
    }

    private function inspection(
        Company $company,
        Branch $branch,
        Project $project,
        RabItem $item,
    ): QualityInspection {
        return QualityInspection::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_item_id' => $item->id,
            'requested_by' => User::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
            ])->id,
        ]);
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => $status,
        ]);
    }

    private function setPeriodStatus(Company $company, Branch $branch, Project $project, string $status): void
    {
        ProjectPeriod::query()
            ->where('project_id', $project->id)
            ->where('year', 2026)
            ->where('month', 3)
            ->firstOrFail()
            ->forceFill(['status' => $status])
            ->saveQuietly();
    }
}
