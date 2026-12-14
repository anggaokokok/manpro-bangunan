<?php

namespace Tests\Feature\Quality;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Services\LabTestService;
use App\Domains\Quality\Services\NonConformanceService;
use App\Domains\Quality\Services\QualityInspectionService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QualityGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
    }

    public function test_flagged_entry_without_inspection_and_lab_is_rejected_at_submit(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05', true);
        $period = $this->groupWith($entry, '2026-03-01', '2026-03-31', $actor);

        $periodSubmittedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'submitted');
        $entryUpdatedBefore = $this->auditCount(ProgressEntry::class, $entry->id, 'updated');

        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'QUALITY_INSPECTION_REQUIRED',
        );

        $this->assertSame('Draft', $entry->fresh()->status);
        $this->assertSame('Draft', $period->fresh()->status);
        // Penolakan gate tidak menulis transisi status kelompok/entry.
        $this->assertSame($periodSubmittedBefore, $this->auditCount(OpnamePeriod::class, $period->id, 'submitted'));
        $this->assertSame($entryUpdatedBefore, $this->auditCount(ProgressEntry::class, $entry->id, 'updated'));
        $this->assertNull($entry->fresh()->submitted_at);
    }

    public function test_accepted_with_signed_minutes_and_pass_with_lab_result_submit_and_finalize(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05', true);
        $this->recordInspection($item, $actor, 'Accepted', '2026-03-10', true);
        $this->recordLab($item, $actor, 'Pass', '2026-03-08', '2026-03-12', true);
        $period = $this->groupWith($entry, '2026-03-01', '2026-03-31', $actor);

        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);
        app(ApprovalService::class)->approve($request->id, $checker->id);

        $this->assertSame('Approved', $period->fresh()->status);
        $this->assertSame('Approved', $entry->fresh()->status);
        $this->assertSame('10.0000', $entry->fresh()->cumulative_volume);
    }

    public function test_covering_rejected_or_failed_result_blocks_despite_earlier_pass(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $this->periodRow($company, $branch, $project, 4);

        // Cabang QC: Accepted+BA lalu Rejected covering.
        $itemQc = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entryQc = $this->recordEntry($company, $branch, $project, $actor, $itemQc, '2026-03-05', true);
        $this->recordInspection($itemQc, $actor, 'Accepted', '2026-03-10', true);
        $this->recordLab($itemQc, $actor, 'Pass', '2026-03-08', '2026-03-12', true);
        $this->recordInspection($itemQc, $actor, 'Rejected', '2026-03-11', false);
        $periodQc = $this->groupWith($entryQc, '2026-03-01', '2026-03-31', $actor);

        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodQc->id, $actor),
            'QUALITY_INSPECTION_REJECTED',
        );
        $this->assertSame('Draft', $entryQc->fresh()->status);
        $this->assertSame('Draft', $periodQc->fresh()->status);

        // Cabang lab: QC lolos, Pass+hasil lalu Fail covering.
        $itemLab = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entryLab = $this->recordEntry($company, $branch, $project, $actor, $itemLab, '2026-04-05', true);
        $this->recordInspection($itemLab, $actor, 'Accepted', '2026-04-10', true);
        $this->recordLab($itemLab, $actor, 'Pass', '2026-04-08', '2026-04-12', true);
        $this->recordLab($itemLab, $actor, 'Fail', '2026-04-09', '2026-04-13', false);
        $periodLab = $this->groupWith($entryLab, '2026-04-01', '2026-04-30', $actor);

        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodLab->id, $actor),
            'LAB_TEST_FAILED',
        );
        $this->assertSame('Draft', $entryLab->fresh()->status);
        $this->assertSame('Draft', $periodLab->fresh()->status);
    }

    public function test_entry_linked_accepted_does_not_cover_sibling_entry(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: false);
        $entryX = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05', true);
        $entryY = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-06', false);
        $this->recordInspection($item, $actor, 'Accepted', '2026-03-10', true, $entryX);
        $period = $this->groupWith($entryX, '2026-03-01', '2026-03-31', $actor, [$entryY]);

        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'QUALITY_INSPECTION_REQUIRED',
        );
        $this->assertSame('Draft', $entryX->fresh()->status);
        $this->assertSame('Draft', $entryY->fresh()->status);
        $this->assertSame('Draft', $period->fresh()->status);

        // Accepted tertaut X meloloskan X: lepas Y lalu submit sukses.
        app(OpnamePeriodService::class)->removeEntries($period->id, [$entryY->id], $actor);
        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);
        $this->assertSame('Submitted', $entryX->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_accepted_without_gate_evidence_and_pass_without_lab_result_do_not_satisfy_gate(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        foreach ([2, 3, 4, 5] as $month) {
            $this->periodRow($company, $branch, $project, $month);
        }

        // Accepted tanpa attachment.
        $itemFeb = $this->rabItem($company, $branch, $project, qc: true, lab: false);
        $entryFeb = $this->recordEntry($company, $branch, $project, $actor, $itemFeb, '2026-02-05', true);
        $this->recordInspection($itemFeb, $actor, 'Accepted', '2026-02-10', false);
        $periodFeb = $this->groupWith($entryFeb, '2026-02-01', '2026-02-28', $actor);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodFeb->id, $actor),
            'QUALITY_INSPECTION_REQUIRED',
        );

        // Accepted dengan attachment Draft (bukan gate-usable).
        $itemMar = $this->rabItem($company, $branch, $project, qc: true, lab: false);
        $entryMar = $this->recordEntry($company, $branch, $project, $actor, $itemMar, '2026-03-05', true);
        $inspection = $this->recordInspection($itemMar, $actor, 'Accepted', '2026-03-10', false);
        $this->draftEvidence(QualityInspection::class, $inspection->id, 'signed_minutes', $itemMar, $actor);
        $periodMar = $this->groupWith($entryMar, '2026-03-01', '2026-03-31', $actor);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodMar->id, $actor),
            'QUALITY_INSPECTION_REQUIRED',
        );

        // Pass tanpa lab_result (QC lolos lebih dulu).
        $itemApr = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entryApr = $this->recordEntry($company, $branch, $project, $actor, $itemApr, '2026-04-05', true);
        $this->recordInspection($itemApr, $actor, 'Accepted', '2026-04-10', true);
        $this->recordLab($itemApr, $actor, 'Pass', '2026-04-08', '2026-04-12', false);
        $periodApr = $this->groupWith($entryApr, '2026-04-01', '2026-04-30', $actor);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodApr->id, $actor),
            'LAB_TEST_REQUIRED',
        );

        // Conditional saja tidak memenuhi.
        $itemMay = $this->rabItem($company, $branch, $project, qc: true, lab: false);
        $entryMay = $this->recordEntry($company, $branch, $project, $actor, $itemMay, '2026-05-05', true);
        $this->recordInspection($itemMay, $actor, 'Conditional', '2026-05-10', true);
        $periodMay = $this->groupWith($entryMay, '2026-05-01', '2026-05-31', $actor);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodMay->id, $actor),
            'QUALITY_INSPECTION_REQUIRED',
        );
    }

    public function test_open_ncr_blocks_until_closed(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $this->periodRow($company, $branch, $project, 4);

        // QC+lab lolos tetapi NCR Open memblokir sampai ditutup.
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05', true);
        $this->recordInspection($item, $actor, 'Accepted', '2026-03-10', true);
        $this->recordLab($item, $actor, 'Pass', '2026-03-08', '2026-03-12', true);
        $ncr = $this->openNcr($item, $actor, '2026-03-15');
        $period = $this->groupWith($entry, '2026-03-01', '2026-03-31', $actor);

        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'NONCONFORMANCE_OPEN',
        );
        $this->assertSame('Draft', $period->fresh()->status);
        $this->assertSame('Draft', $entry->fresh()->status);

        app(NonConformanceService::class)->close($ncr->id, [
            'corrective_action' => 'Perbaiki dan uji ulang.',
            'closed_date' => '2026-03-16',
        ], $actor);
        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);
        $this->assertSame('Submitted', $period->fresh()->status);
        $this->assertSame('Submitted', $entry->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);

        // NCR pada item TANPA flag juga memblokir (C-1).
        $itemPlain = $this->rabItem($company, $branch, $project, qc: false, lab: false);
        $entryPlain = $this->recordEntry($company, $branch, $project, $actor, $itemPlain, '2026-04-05', true);
        $this->openNcr($itemPlain, $actor, '2026-04-15');
        $periodPlain = $this->groupWith($entryPlain, '2026-04-01', '2026-04-30', $actor);

        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodPlain->id, $actor),
            'NONCONFORMANCE_OPEN',
        );
        $this->assertSame('Draft', $periodPlain->fresh()->status);
        $this->assertSame('Draft', $entryPlain->fresh()->status);
    }

    public function test_unflagged_item_needs_no_inspection_or_lab(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $item = $this->rabItem($company, $branch, $project, qc: false, lab: false);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05', true);
        $period = $this->groupWith($entry, '2026-03-01', '2026-03-31', $actor);

        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);
        app(ApprovalService::class)->approve($request->id, $checker->id);

        $this->assertSame('Approved', $period->fresh()->status);
        $this->assertSame('Approved', $entry->fresh()->status);
    }

    public function test_final_approval_rechecks_quality_lab_and_ncr_gates(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        foreach ([3, 4, 5] as $month) {
            $this->periodRow($company, $branch, $project, $month);
        }

        // Cabang NCR: dibuka sesudah submit.
        [$periodNcr, $entryNcr, $requestNcr, $reportNcr] = $this->submittedFlaggedGroup(
            $company, $branch, $project, $actor, '2026-03-05', '2026-03-01', '2026-03-31',
            '2026-03-10', '2026-03-08', '2026-03-12',
        );
        $this->openNcr($entryNcr->rabItem, $actor, '2026-03-15');
        $this->assertFinalGateRollback(
            $periodNcr, $entryNcr, $requestNcr, $reportNcr, $checker, 'NONCONFORMANCE_OPEN',
        );

        // Cabang inspeksi: Rejected covering sesudah submit.
        [$periodQc, $entryQc, $requestQc, $reportQc] = $this->submittedFlaggedGroup(
            $company, $branch, $project, $actor, '2026-04-05', '2026-04-01', '2026-04-30',
            '2026-04-10', '2026-04-08', '2026-04-12',
        );
        $this->recordInspection($entryQc->rabItem, $actor, 'Rejected', '2026-04-15', false);
        $this->assertFinalGateRollback(
            $periodQc, $entryQc, $requestQc, $reportQc, $checker, 'QUALITY_INSPECTION_REJECTED',
        );

        // Cabang lab: Fail covering sesudah submit.
        [$periodLab, $entryLab, $requestLab, $reportLab] = $this->submittedFlaggedGroup(
            $company, $branch, $project, $actor, '2026-05-05', '2026-05-01', '2026-05-31',
            '2026-05-10', '2026-05-08', '2026-05-12',
        );
        $this->recordLab($entryLab->rabItem, $actor, 'Fail', '2026-05-09', '2026-05-14', false);
        $this->assertFinalGateRollback(
            $periodLab, $entryLab, $requestLab, $reportLab, $checker, 'LAB_TEST_FAILED',
        );
    }

    public function test_gate_order_photos_before_quality(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05', true, includeAfter: false);
        $period = $this->groupWith($entry, '2026-03-01', '2026-03-31', $actor);

        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'PROGRESS_PHOTO_AFTER_REQUIRED',
        );
        $this->assertSame('Draft', $entry->fresh()->status);
        $this->assertSame('Draft', $period->fresh()->status);
    }

    private function assertFinalGateRollback(
        OpnamePeriod $period,
        ProgressEntry $entry,
        ApprovalRequest $request,
        DailyReport $report,
        User $checker,
        string $code,
    ): void {
        $periodApprovedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'approved');
        $entryUpdatedBefore = $this->auditCount(ProgressEntry::class, $entry->id, 'updated');

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request->id, $checker->id),
            $code,
        );

        $this->assertSame('Submitted', $period->fresh()->status);
        $this->assertSame('Submitted', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->verified_by);
        $this->assertNull($entry->fresh()->cumulative_volume);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
        foreach (['photo_before', 'photo_during', 'photo_after'] as $type) {
            $this->assertSame(
                DocumentAttachment::STATUS_SUBMITTED,
                $entry->attachments()->where('type', $type)->first()->status,
                $type,
            );
        }
        $this->assertSame(DailyReport::STATUS_SUBMITTED, $report->fresh()->status);
        $this->assertSame($periodApprovedBefore, $this->auditCount(OpnamePeriod::class, $period->id, 'approved'));
        $this->assertSame($entryUpdatedBefore, $this->auditCount(ProgressEntry::class, $entry->id, 'updated'));
    }

    /**
     * @return array{OpnamePeriod, ProgressEntry, ApprovalRequest, DailyReport}
     */
    private function submittedFlaggedGroup(
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        string $entryDate,
        string $periodStart,
        string $periodEnd,
        string $inspectionDate,
        string $sampleDate,
        string $testDate,
    ): array {
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, $entryDate, true);
        $this->recordInspection($item, $actor, 'Accepted', $inspectionDate, true);
        $this->recordLab($item, $actor, 'Pass', $sampleDate, $testDate, true);
        $period = $this->groupWith($entry, $periodStart, $periodEnd, $actor);
        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);

        return [$period, $entry, $request, $entry->dailyReport];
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
     * @return array{Company, Branch, Project, User, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker->assignRole('Project Manager');

        return [$company, $branch, $project, $actor, $checker];
    }

    private function rabItem(Company $company, Branch $branch, Project $project, bool $qc, bool $lab): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000',
            'requires_qc_inspection' => $qc,
            'requires_lab_test' => $lab,
        ]);
    }

    private function recordEntry(
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        RabItem $item,
        string $progressDate,
        bool $includeBefore,
        bool $includeAfter = true,
    ): ProgressEntry {
        $report = DailyReport::query()
            ->where('project_id', $project->id)
            ->whereDate('report_date', $progressDate)
            ->first()
            ?? DailyReport::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'reported_by' => $actor->id,
                'report_date' => $progressDate, 'status' => DailyReport::STATUS_SUBMITTED,
            ]);

        $entry = ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_DRAFT, 'period_volume' => '10.0000',
            'progress_date' => $progressDate, 'opname_period_id' => null,
        ]);
        $this->attachCompleteEvidence($entry, $actor, $includeBefore, $includeAfter);

        return $entry;
    }

    private function attachCompleteEvidence(ProgressEntry $entry, User $actor, bool $includeBefore, bool $includeAfter = true): void
    {
        $this->factoryAttachment($entry, 'backup_quantity', $actor);
        $this->factoryAttachment($entry, 'photo_during', $actor);

        if ($includeAfter) {
            $this->factoryAttachment($entry, 'photo_after', $actor);
        }

        if ($includeBefore) {
            $this->factoryAttachment($entry, 'photo_before', $actor);
        }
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

    private function draftEvidence(string $attachableType, int $attachableId, string $type, RabItem $item, User $actor): DocumentAttachment
    {
        return DocumentAttachment::factory()->create([
            'company_id' => $item->company_id, 'branch_id' => $item->branch_id,
            'project_id' => $item->project_id,
            'attachable_type' => $attachableType, 'attachable_id' => $attachableId,
            'type' => $type, 'status' => DocumentAttachment::STATUS_DRAFT,
            'uploaded_by' => $actor->id, 'revision_number' => 1,
        ]);
    }

    /**
     * @param  list<ProgressEntry>  $extraEntries
     */
    private function groupWith(ProgressEntry $first, string $start, string $end, User $actor, array $extraEntries = []): OpnamePeriod
    {
        $service = app(OpnamePeriodService::class);
        $period = $service->create([
            'project_id' => (int) $first->project_id, 'period_type' => 'Monthly',
            'period_start' => $start, 'period_end' => $end,
        ], $actor);
        $service->addEntries($period->id, array_map(
            static fn (ProgressEntry $entry): int => (int) $entry->id,
            [$first, ...$extraEntries],
        ), $actor);

        return $period;
    }

    private function recordInspection(
        RabItem $item,
        User $actor,
        string $result,
        string $inspectionDate,
        bool $withEvidence,
        ?ProgressEntry $entry = null,
    ): QualityInspection {
        $service = app(QualityInspectionService::class);
        $data = [
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => $inspectionDate,
        ];

        if ($entry !== null) {
            $data['progress_entry_id'] = $entry->id;
        }

        $inspection = $service->create($data, $actor);

        if ($withEvidence) {
            $service->attachEvidence(
                $inspection->id, 'signed_minutes', UploadedFile::fake()->create('ba.pdf'), $actor,
            );
        }

        $service->recordResult($inspection->id, ['result' => $result], $actor);

        return $inspection->fresh();
    }

    private function recordLab(
        RabItem $item,
        User $actor,
        string $status,
        string $sampleDate,
        string $testDate,
        bool $withEvidence,
    ): LabTest {
        $service = app(LabTestService::class);
        $lab = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => $sampleDate,
        ], $actor);

        if ($withEvidence) {
            $service->attachResult($lab->id, UploadedFile::fake()->create('lab.pdf'), $actor);
        }

        $service->recordResult($lab->id, [
            'test_date' => $testDate, 'result_value' => '28.5',
            'result_unit' => 'MPa', 'result_status' => $status,
        ], $actor);

        return $lab->fresh();
    }

    private function openNcr(RabItem $item, User $actor, string $reportedDate): NonConformance
    {
        return app(NonConformanceService::class)->create([
            'rab_item_id' => $item->id,
            'reported_date' => $reportedDate,
            'description' => 'Ketidaksesuaian mutu.',
        ], $actor);
    }

    private function periodRow(Company $company, Branch $branch, Project $project, int $month): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => $month,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);
    }

    private function seedApprovalChain(Company $company): void
    {
        app(ApprovalConfigService::class)->seedDefault('opname_period', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
    }
}
