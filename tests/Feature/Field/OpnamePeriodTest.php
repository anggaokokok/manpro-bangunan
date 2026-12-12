<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Filament\Resources\Pages\CreateOpnamePeriod;
use App\Domains\Field\Filament\Resources\Pages\ViewOpnamePeriod;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OpnamePeriodTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_overlap_and_numbering(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(OpnamePeriodService::class);

        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        ], $actor);

        $this->assertSame('KNS-JKT-PRJ001-OPNAME_PERIOD-2026-000001', $period->number);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $period->status);
        $this->assertSame((int) $company->id, (int) $period->company_id);
        $this->assertSame((int) $branch->id, (int) $period->branch_id);

        // Periode tumpang tindih (Draft lain) -> OPNAME_PERIOD_OVERLAP,
        // dan kegagalan itu tidak membakar nomor: create valid berikutnya
        // tetap 000002 untuk rentang tidak tumpang tindih.
        try {
            $service->create([
                'project_id' => $project->id, 'period_type' => 'Weekly',
                'period_start' => '2026-03-15', 'period_end' => '2026-03-21',
            ], $actor);
            $this->fail('Periode tumpang tindih harus OPNAME_PERIOD_OVERLAP.');
        } catch (DomainException $e) {
            $this->assertSame('OPNAME_PERIOD_OVERLAP', $e->getMessage());
        }

        $april = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-04-01', 'period_end' => '2026-04-30',
        ], $actor);

        $this->assertSame('KNS-JKT-PRJ001-OPNAME_PERIOD-2026-000002', $april->number);
    }

    public function test_add_entries_requires_draft_submitted_report_entry_in_range(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(OpnamePeriodService::class);

        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        ], $actor);
        $april = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-04-01', 'period_end' => '2026-04-30',
        ], $actor);

        // Laporan induk masih Draft -> PROGRESS_REPORT_NOT_SUBMITTED.
        $draftReport = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_DRAFT);
        $onDraftReport = $this->recordEntry($company, $branch, $project, $actor, $draftReport, $item, '10.0000', '2026-03-05');
        $this->assertDomainCode(
            fn () => $service->addEntries($period->id, [$onDraftReport->id], $actor),
            'PROGRESS_REPORT_NOT_SUBMITTED',
        );
        $this->assertNull($onDraftReport->fresh()->opname_period_id);

        // Entry layak (Draft, laporan Submitted, dalam rentang) masuk
        // kelompok dan tetap Draft; memasukkannya ke kelompok lain
        // sesudahnya ditolak PROGRESS_ENTRY_ALREADY_GROUPED.
        $submittedReport = $this->recordReport($company, $branch, $project, $actor, '2026-03-06', DailyReport::STATUS_SUBMITTED);
        $eligible = $this->recordEntry($company, $branch, $project, $actor, $submittedReport, $item, '10.0000', '2026-03-05');
        $service->addEntries($period->id, [$eligible->id], $actor);
        $this->assertSame($period->id, (int) $eligible->fresh()->opname_period_id);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $eligible->fresh()->status);

        $this->assertDomainCode(
            fn () => $service->addEntries($april->id, [$eligible->id], $actor),
            'PROGRESS_ENTRY_ALREADY_GROUPED',
        );

        // Tanggal progres di luar rentang periode ->
        // PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD.
        $outside = $this->recordEntry($company, $branch, $project, $actor, $submittedReport, $item, '10.0000', '2026-04-15');
        $this->assertDomainCode(
            fn () => $service->addEntries($period->id, [$outside->id], $actor),
            'PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD',
        );
        $this->assertNull($outside->fresh()->opname_period_id);

        // Lintas proyek -> PROGRESS_ENTRY_PROJECT_MISMATCH.
        $otherProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
        ]);
        $otherItem = $this->rabItem($company, $branch, $otherProject);
        $otherReport = $this->recordReport($company, $branch, $otherProject, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);
        $foreign = $this->recordEntry($company, $branch, $otherProject, $actor, $otherReport, $otherItem, '10.0000', '2026-03-05');
        $this->assertDomainCode(
            fn () => $service->addEntries($period->id, [$foreign->id], $actor),
            'PROGRESS_ENTRY_PROJECT_MISMATCH',
        );

        // Daftar entry kosong ditolak validasi.
        try {
            $service->addEntries($period->id, [], $actor);
            $this->fail('addEntries kosong harus ValidationException.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_add_and_remove_entries_grouping(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(OpnamePeriodService::class);
        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        ], $actor);

        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);
        $member = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', '2026-03-05');
        $stranger = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '5.0000', '2026-03-06');

        $service->addEntries($period->id, [$member->id], $actor);

        // Mengeluarkan entry asing (bukan anggota kelompok ini)
        // diabaikan tanpa error; anggota dilepas ke Draft lepas
        // kelompok.
        $service->removeEntries($period->id, [$stranger->id, $member->id], $actor);
        $this->assertNull($member->fresh()->opname_period_id);
        $this->assertNull($stranger->fresh()->opname_period_id);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $member->fresh()->status);
    }

    public function test_submit_rechecks_reserved_volume_for_group(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);

        $item = $this->rabItem($company, $branch, $project);
        $service = app(OpnamePeriodService::class);

        // Dua entry Draft item sama (30 + 30) dibuat lebih dulu
        // (total reservasi saat create 60 <= 100: sah), lalu
        // dikelompokkan pada periode Maret.
        $report = app(DailyReportService::class)->create([
            'project_id' => $project->id, 'report_date' => '2026-03-05',
        ], $actor);
        $entryService = app(ProgressEntryService::class);
        $first = $entryService->create([
            'daily_report_id' => $report->id, 'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05', 'period_volume' => '30.0000',
        ], $actor);
        $second = $entryService->create([
            'daily_report_id' => $report->id, 'rab_item_id' => $item->id,
            'progress_date' => '2026-03-06', 'period_volume' => '30.0000',
        ], $actor);
        app(DailyReportService::class)->submit($report->id, $actor);

        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        ], $actor);
        // Pengelompokan sah terhadap reservasi saat itu
        // (30 + 30 = 60 <= 100).
        $service->addEntries($period->id, [$first->id, $second->id], $actor);

        // Entry Submitted kelompok lain menahan 50 lagi dari
        // volume 100 sesudah pengelompokan — keadaan yang harus
        // ditolak pemeriksaan ulang reservasi pada submit
        // kelompok: 50 + 30 + 30 = 110 > 100.
        $otherPeriod = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-02-01', 'period_end' => '2026-02-28',
        ], $actor);
        $otherReport = $this->recordReport($company, $branch, $project, $actor, '2026-02-10', DailyReport::STATUS_SUBMITTED);
        $this->recordEntry($company, $branch, $project, $actor, $otherReport, $item, '50.0000', '2026-02-10', ProgressEntry::STATUS_SUBMITTED, $otherPeriod->id);
        $this->attachCompleteEvidence($first, $actor, true);
        $this->attachCompleteEvidence($second, $actor, false);

        $this->assertDomainCode(
            fn () => $service->submitForApproval($period->id, $actor),
            'PROGRESS_VOLUME_EXCEEDED',
        );

        // Submit gagal reservasi: tidak ada entry yang berubah
        // status, kelompok tetap Draft, tidak ada request approval.
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $first->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $second->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $period->fresh()->status);
        $this->assertSame(0, ApprovalRequest::query()
            ->where('subject_type', OpnamePeriod::class)
            ->where('subject_id', $period->id)
            ->count());
    }

    public function test_submit_enforces_evidence_and_shop_drawing_and_period_gates(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_CLOSED);
        $this->periodRow($company, $branch, $project, 5, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);

        // (a) Tanpa foto after -> PROGRESS_PHOTO_AFTER_REQUIRED,
        // sebelum status entry berubah.
        [$periodA, $entryA] = $this->groupedEntry($service, $company, $branch, $project, $actor, false, '2026-03-01', '2026-03-31', '2026-03-05');
        $this->factoryAttachment($entryA, 'backup_quantity', $actor);
        $this->factoryAttachment($entryA, 'photo_before', $actor);
        $this->factoryAttachment($entryA, 'photo_during', $actor);
        $this->assertDomainCode(
            fn () => $service->submitForApproval($periodA->id, $actor),
            'PROGRESS_PHOTO_AFTER_REQUIRED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryA->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $periodA->fresh()->status);

        // (b) Item berflag shop drawing tanpa drawing Approved ->
        // SHOP_DRAWING_NOT_APPROVED (sesudah gate bukti lolos),
        // sebelum status entry berubah.
        [$periodB, $entryB] = $this->groupedEntry($service, $company, $branch, $project, $actor, true, '2026-05-01', '2026-05-31', '2026-05-05');
        $this->attachCompleteEvidence($entryB, $actor, true);
        $this->assertDomainCode(
            fn () => $service->submitForApproval($periodB->id, $actor),
            'SHOP_DRAWING_NOT_APPROVED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryB->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $periodB->fresh()->status);

        // (c) Tanggal entry pada periode Closed -> PERIOD_CLOSED,
        // sebelum status entry berubah.
        [$periodC, $entryC] = $this->groupedEntry($service, $company, $branch, $project, $actor, false, '2026-04-01', '2026-04-30', '2026-04-10');
        $this->attachCompleteEvidence($entryC, $actor, true);
        $this->assertDomainCode(
            fn () => $service->submitForApproval($periodC->id, $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryC->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $periodC->fresh()->status);
    }

    public function test_submit_marks_entries_submitted_and_second_submit_hits_pending_guard(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);

        [$period, $entry] = $this->groupedEntry($service, $company, $branch, $project, $actor, false, '2026-03-01', '2026-03-31', '2026-03-05');
        $this->attachCompleteEvidence($entry, $actor, true);

        $periodSubmittedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'submitted');
        $periodUpdatedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'updated');
        $entrySubmittedBefore = $this->auditCount(ProgressEntry::class, $entry->id, 'submitted');
        $entryUpdatedBefore = $this->auditCount(ProgressEntry::class, $entry->id, 'updated');

        $request = $service->submitForApproval($period->id, $actor);

        $this->assertSame('opname_period', $request->subject_key);
        $this->assertSame(OpnamePeriod::class, $request->subject_type);
        $this->assertSame($period->id, (int) $request->subject_id);

        $freshPeriod = $period->fresh();
        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $freshPeriod->status);
        $this->assertSame($actor->id, (int) $freshPeriod->submitted_by);
        $this->assertNotNull($freshPeriod->submitted_at);

        $freshEntry = $entry->fresh();
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $freshEntry->status);
        $this->assertNotNull($freshEntry->submitted_at);
        $this->assertSame($period->id, (int) $freshEntry->opname_period_id);

        // Audit: tepat satu `submitted` manual pada kelompok
        // (tanpa baris updated generik kelompok), dan satu baris
        // `updated` generik per entry (tanpa audit submitted).
        $this->assertSame($periodSubmittedBefore + 1, $this->auditCount(OpnamePeriod::class, $period->id, 'submitted'));
        $this->assertSame($periodUpdatedBefore, $this->auditCount(OpnamePeriod::class, $period->id, 'updated'));
        $this->assertSame($entrySubmittedBefore, $this->auditCount(ProgressEntry::class, $entry->id, 'submitted'));
        $this->assertSame($entryUpdatedBefore + 1, $this->auditCount(ProgressEntry::class, $entry->id, 'updated'));

        // Submit kedua selagi Pending -> APPROVAL_ALREADY_PENDING,
        // tanpa request kedua.
        $this->assertDomainCode(
            fn () => $service->submitForApproval($period->id, $actor),
            'APPROVAL_ALREADY_PENDING',
        );
        $this->assertSame(1, ApprovalRequest::query()
            ->where('subject_type', OpnamePeriod::class)
            ->where('subject_id', $period->id)
            ->count());
    }

    public function test_closed_project_and_out_of_scope_actor_are_rejected(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(OpnamePeriodService::class);

        // Proyek Closed menolak pembuatan kelompok.
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED,
        ]);
        $this->assertDomainCode(
            fn () => $service->create([
                'project_id' => $closedProject->id, 'period_type' => 'Monthly',
                'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            ], $actor),
            'PROJECT_CLOSED',
        );

        // Aktor luar scope (company lain) ditolak strict pada create.
        $otherCompany = Company::factory()->create();
        $outsider = User::factory()->create(['company_id' => $otherCompany->id]);
        try {
            $service->create([
                'project_id' => $project->id, 'period_type' => 'Monthly',
                'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            ], $outsider);
            $this->fail('Aktor luar scope harus AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Proyek yang kemudian Closed menolak submit kelompok yang
        // sudah terbentuk, dan aktor luar scope ditolak pada
        // addEntries.
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        [$period, $entry] = $this->groupedEntry($service, $company, $branch, $project, $actor, false, '2026-03-01', '2026-03-31', '2026-03-05');
        $this->attachCompleteEvidence($entry, $actor, true);

        try {
            $service->addEntries($period->id, [$entry->id], $outsider);
            $this->fail('Aktor luar scope harus AuthorizationException pada addEntries.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $project->forceFill(['status' => Project::STATUS_CLOSED]);
        $project->saveQuietly();
        $this->assertDomainCode(
            fn () => $service->submitForApproval($period->id, $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entry->fresh()->status);
    }

    public function test_filament_create_opname_period_calls_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $actor->givePermissionTo(['field.opname-periods.view', 'field.opname-periods.create', 'field.opname-periods.update', 'approvals.requests.submit']);
        $this->actingAs($actor);

        Livewire::test(CreateOpnamePeriod::class)
            ->fillForm([
                'project_id' => $project->id,
                'period_type' => 'Monthly',
                'period_start' => '2026-03-01',
                'period_end' => '2026-03-31',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $period = OpnamePeriod::query()->sole();
        $this->assertSame('KNS-JKT-PRJ001-OPNAME_PERIOD-2026-000001', $period->number);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $period->status);
        $this->assertSame($project->id, (int) $period->project_id);
    }

    public function test_filament_view_opname_period_add_entries_and_submit_actions(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo(['field.opname-periods.view', 'field.opname-periods.create', 'field.opname-periods.update', 'approvals.requests.submit']);
        $this->actingAs($actor);

        $service = app(OpnamePeriodService::class);
        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        ], $actor);

        $item = $this->rabItem($company, $branch, $project);
        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', '2026-03-05');
        $this->attachCompleteEvidence($entry, $actor, true);

        Livewire::test(ViewOpnamePeriod::class, ['record' => $period->id])
            ->assertActionVisible('add_entries')
            ->callAction('add_entries', data: [
                'progress_entry_ids' => [$entry->id],
            ])
            ->assertActionVisible('submit_approval')
            ->callAction('submit_approval');

        $this->assertSame($period->id, (int) $entry->fresh()->opname_period_id);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entry->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $period->fresh()->status);
        $this->assertDatabaseHas('approval_requests', [
            'subject_type' => OpnamePeriod::class,
            'subject_id' => $period->id,
            'subject_key' => 'opname_period',
            'submitted_by' => $actor->id,
            'status' => ApprovalRequest::STATUS_PENDING,
        ]);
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

    private function auditCount(string $auditableType, int $auditableId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', $auditableType)
            ->where('auditable_id', $auditableId)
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
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $actor];
    }

    private function rabItem(Company $company, Branch $branch, Project $project, bool $flagged = false): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000', 'requires_shop_drawing' => $flagged,
        ]);
    }

    private function recordReport(Company $company, Branch $branch, Project $project, User $actor, string $date, string $status): DailyReport
    {
        return DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'reported_by' => $actor->id,
            'report_date' => $date, 'status' => $status,
        ]);
    }

    private function recordEntry(Company $company, Branch $branch, Project $project, User $actor, DailyReport $report, RabItem $item, string $volume, string $progressDate, string $status = ProgressEntry::STATUS_DRAFT, ?int $opnamePeriodId = null): ProgressEntry
    {
        return ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => $status, 'period_volume' => $volume,
            'progress_date' => $progressDate, 'opname_period_id' => $opnamePeriodId,
        ]);
    }

    /**
     * Kelompok periode baru berisi satu entry Draft (item baru,
     * laporan Submitted) yang sudah dikelompokkan lewat service.
     *
     * @return array{OpnamePeriod, ProgressEntry}
     */
    private function groupedEntry(OpnamePeriodService $service, Company $company, Branch $branch, Project $project, User $actor, bool $flagged, string $periodStart, string $periodEnd, string $progressDate): array
    {
        $item = $this->rabItem($company, $branch, $project, $flagged);
        $report = $this->recordReport($company, $branch, $project, $actor, $progressDate, DailyReport::STATUS_SUBMITTED);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', $progressDate);

        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => $periodStart, 'period_end' => $periodEnd,
        ], $actor);
        $service->addEntries($period->id, [$entry->id], $actor);

        return [$period, $entry];
    }

    private function factoryAttachment(ProgressEntry $entry, string $type, User $actor): DocumentAttachment
    {
        $revisionNumber = (int) (DocumentAttachment::query()
            ->where('attachable_type', ProgressEntry::class)
            ->where('attachable_id', $entry->id)
            ->where('type', $type)
            ->max('revision_number') ?? 0) + 1;

        return DocumentAttachment::factory()->create([
            'company_id' => $entry->company_id, 'branch_id' => $entry->branch_id,
            'project_id' => $entry->project_id,
            'attachable_type' => ProgressEntry::class, 'attachable_id' => $entry->id,
            'type' => $type, 'status' => DocumentAttachment::STATUS_SUBMITTED,
            'uploaded_by' => $actor->id, 'revision_number' => $revisionNumber,
        ]);
    }

    private function attachCompleteEvidence(ProgressEntry $entry, User $actor, bool $includeBefore): void
    {
        $this->factoryAttachment($entry, 'backup_quantity', $actor);
        $this->factoryAttachment($entry, 'photo_during', $actor);
        $this->factoryAttachment($entry, 'photo_after', $actor);

        if ($includeBefore) {
            $this->factoryAttachment($entry, 'photo_before', $actor);
        }
    }

    private function periodRow(Company $company, Branch $branch, Project $project, int $month, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => $month,
            'status' => $status,
        ]);
    }

    private function seedApprovalChain(Company $company): void
    {
        app(ApprovalConfigService::class)->seedDefault('opname_period', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
    }
}
