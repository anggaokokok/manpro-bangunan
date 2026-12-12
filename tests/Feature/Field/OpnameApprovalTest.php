<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Field\Services\ProgressEvidenceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OpnameApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_final_approval_approves_entries_photos_and_locks_report(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);

        // Kelompok Submitted berisi entry pertama lengkap (backup+before+
        // during+after Submitted) dan entry kedua lengkap (tanpa before).
        [$period, $request, $entries] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '40.0000', 'progress_date' => '2026-03-05', 'include_before' => true],
                ['volume' => '10.0000', 'progress_date' => '2026-03-06', 'include_before' => false],
            ],
        );
        [$first, $second] = $entries;

        $periodApprovedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'approved');
        $periodUpdatedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'updated');
        $firstUpdatedBefore = $this->auditCount(ProgressEntry::class, $first->id, 'updated');
        $secondUpdatedBefore = $this->auditCount(ProgressEntry::class, $second->id, 'updated');

        // Checker berbeda dari submitter meng-approve via ApprovalService.
        app(ApprovalService::class)->approve($request->id, $checker->id);

        $this->assertSame('Approved', $period->fresh()->status);
        $this->assertSame($checker->id, (int) $period->fresh()->approved_by);
        $this->assertNotNull($period->fresh()->approved_at);
        $this->assertNull($period->fresh()->rejection_reason);
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $request->fresh()->status);

        $this->assertSame('Approved', $first->fresh()->status);
        $this->assertSame($checker->id, $first->fresh()->verified_by);
        $this->assertNotNull($first->fresh()->approved_at);
        $this->assertSame('40.0000', $first->fresh()->cumulative_volume);
        $this->assertSame('Approved', $second->fresh()->status);
        $this->assertSame($checker->id, $second->fresh()->verified_by);
        $this->assertSame('50.0000', $second->fresh()->cumulative_volume);

        $this->assertSame('Approved', $first->attachments()->where('type', 'photo_before')->first()->status);
        $this->assertSame('Submitted', $first->attachments()->where('type', 'backup_quantity')->first()->status);
        $this->assertSame('Approved', $first->attachments()->where('type', 'photo_during')->first()->status);
        $this->assertSame('Approved', $first->attachments()->where('type', 'photo_after')->first()->status);
        $this->assertSame('Approved', $second->attachments()->where('type', 'photo_during')->first()->status);
        $this->assertSame('Approved', $second->attachments()->where('type', 'photo_after')->first()->status);
        $this->assertSame('Submitted', $second->attachments()->where('type', 'backup_quantity')->first()->status);

        $this->assertSame('Locked', $report->fresh()->status);
        $this->assertNotNull($report->fresh()->locked_at);

        // Audit: tepat satu `approved` manual pada kelompok tanpa
        // baris updated generik kelompok; satu `updated` generik
        // per entry untuk transisinya.
        $this->assertSame($periodApprovedBefore + 1, $this->auditCount(OpnamePeriod::class, $period->id, 'approved'));
        $this->assertSame($periodUpdatedBefore, $this->auditCount(OpnamePeriod::class, $period->id, 'updated'));
        $this->assertSame($firstUpdatedBefore + 1, $this->auditCount(ProgressEntry::class, $first->id, 'updated'));
        $this->assertSame($secondUpdatedBefore + 1, $this->auditCount(ProgressEntry::class, $second->id, 'updated'));
        $this->assertSame(1, $this->auditCount(DailyReport::class, $report->id, 'locked'));
    }

    public function test_submit_and_final_approval_both_enforce_shop_drawing_gate(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);

        // Item berflag: submit ditolak selagi drawing belum Approved.
        $item = $this->rabItem($company, $branch, $project, true);
        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', '2026-03-05');
        $this->attachCompleteEvidence($entry, $actor, true);

        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
        ], $actor);
        $service->addEntries($period->id, [$entry->id], $actor);

        $this->assertDomainCode(
            fn () => $service->submitForApproval($period->id, $actor),
            'SHOP_DRAWING_NOT_APPROVED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entry->fresh()->status);

        // Drawing di-approve -> submit lolos.
        $drawing = $this->factoryShopDrawing($item, $actor, DocumentAttachment::STATUS_APPROVED);
        $request = $service->submitForApproval($period->id, $actor);
        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $period->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entry->fresh()->status);

        // Drawing kemudian disupersede (attachment Approved -> Superseded
        // lewat factory forceFill persis efek
        // DocumentAttachmentService::supersede) -> approve final ditolak
        // SHOP_DRAWING_NOT_APPROVED; kelompok tetap Submitted, entry tetap
        // Submitted, tidak ada foto yang Approved.
        $drawing->forceFill(['status' => DocumentAttachment::STATUS_SUPERSEDED]);
        $drawing->saveQuietly();

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request->id, $checker->id),
            'SHOP_DRAWING_NOT_APPROVED',
        );

        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $period->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entry->fresh()->status);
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
    }

    public function test_rejection_returns_entries_to_draft_and_releases_group(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);

        [$period, $request, $entries] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '10.0000', 'progress_date' => '2026-03-05', 'include_before' => true],
            ],
        );
        $entry = $entries[0];

        $periodRejectedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'rejected');
        $periodUpdatedBefore = $this->auditCount(OpnamePeriod::class, $period->id, 'updated');
        $entryUpdatedBefore = $this->auditCount(ProgressEntry::class, $entry->id, 'updated');

        app(ApprovalService::class)->reject($request->id, $checker->id, 'Volume belum sesuai bukti.');

        $this->assertSame(OpnamePeriod::STATUS_REJECTED, $period->fresh()->status);
        $this->assertSame('Volume belum sesuai bukti.', $period->fresh()->rejection_reason);
        $this->assertNull($period->fresh()->approved_by);
        $this->assertSame(ApprovalRequest::STATUS_REJECTED, $request->fresh()->status);

        $freshEntry = $entry->fresh();
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $freshEntry->status);
        $this->assertNull($freshEntry->opname_period_id);
        $this->assertNull($freshEntry->submitted_at);
        $this->assertNull($freshEntry->verified_by);
        $this->assertNull($freshEntry->cumulative_volume);

        $this->assertSame(DailyReport::STATUS_SUBMITTED, $report->fresh()->status);
        foreach (['backup_quantity', 'photo_before', 'photo_during', 'photo_after'] as $type) {
            $this->assertSame(
                DocumentAttachment::STATUS_SUBMITTED,
                $entry->attachments()->where('type', $type)->first()->status,
                $type,
            );
        }

        $this->assertSame($periodRejectedBefore + 1, $this->auditCount(OpnamePeriod::class, $period->id, 'rejected'));
        $this->assertSame($periodUpdatedBefore, $this->auditCount(OpnamePeriod::class, $period->id, 'updated'));
        $this->assertSame($entryUpdatedBefore + 1, $this->auditCount(ProgressEntry::class, $entry->id, 'updated'));

        // Entry dapat dikelompokkan dan diajukan ulang — submit kelompok
        // (Rejected yang sama lewat addEntries Task 4) sampai Approved
        // berhasil.
        $service->addEntries($period->id, [$entry->id], $actor);
        $secondRequest = $service->submitForApproval($period->id, $actor);
        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $period->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entry->fresh()->status);

        app(ApprovalService::class)->approve($secondRequest->id, $checker->id);

        $this->assertSame(OpnamePeriod::STATUS_APPROVED, $period->fresh()->status);
        $this->assertNull($period->fresh()->rejection_reason);
        $this->assertSame(ProgressEntry::STATUS_APPROVED, $entry->fresh()->status);
        $this->assertSame('10.0000', $entry->fresh()->cumulative_volume);
        $this->assertSame(DailyReport::STATUS_LOCKED, $report->fresh()->status);
    }

    public function test_maker_cannot_approve_own_opname(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);

        [$period, $request, $entries] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '10.0000', 'progress_date' => '2026-03-05', 'include_before' => true],
            ],
        );
        $entry = $entries[0];

        // Executor sama dengan submitter -> penolakan existing
        // ApprovalService, status tidak berubah.
        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request->id, $actor->id),
            'SELF_APPROVAL_FORBIDDEN',
        );

        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $period->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entry->fresh()->status);
        $this->assertNull($entry->fresh()->cumulative_volume);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(DailyReport::STATUS_SUBMITTED, $report->fresh()->status);
    }

    public function test_final_approval_rechecks_period_and_evidence(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $service = app(OpnamePeriodService::class);

        // (a) Periode ditutup antara submit dan approve -> PERIOD_CLOSED
        // dan approval gagal tanpa entry Approved.
        $marchRow = $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $itemA = $this->rabItem($company, $branch, $project);
        $reportA = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);
        [$periodA, $requestA, $entriesA] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $itemA, $reportA,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '10.0000', 'progress_date' => '2026-03-05', 'include_before' => true],
            ],
        );
        $entryA = $entriesA[0];

        app(PeriodLockService::class)->lock($marchRow->id, $actor->id);

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($requestA->id, $checker->id),
            'PERIOD_CLOSED',
        );
        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $periodA->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entryA->fresh()->status);
        $this->assertNull($entryA->fresh()->verified_by);
        $this->assertNull($entryA->fresh()->cumulative_volume);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $requestA->fresh()->status);
        $this->assertSame(
            DocumentAttachment::STATUS_SUBMITTED,
            $entryA->attachments()->where('type', 'photo_during')->first()->status,
        );
        $this->assertSame(DailyReport::STATUS_SUBMITTED, $reportA->fresh()->status);

        // (b) Foto after berubah Rejected sesudah submit ->
        // PROGRESS_PHOTO_AFTER_REQUIRED pada approve.
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $itemB = $this->rabItem($company, $branch, $project);
        $reportB = $this->recordReport($company, $branch, $project, $actor, '2026-04-10', DailyReport::STATUS_SUBMITTED);
        [$periodB, $requestB, $entriesB] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $itemB, $reportB,
            '2026-04-01', '2026-04-30',
            [
                ['volume' => '10.0000', 'progress_date' => '2026-04-10', 'include_before' => true],
            ],
        );
        $entryB = $entriesB[0];

        $photoAfter = $entryB->attachments()->where('type', 'photo_after')->first();
        $photoAfter->forceFill(['status' => DocumentAttachment::STATUS_REJECTED]);
        $photoAfter->saveQuietly();

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($requestB->id, $checker->id),
            'PROGRESS_PHOTO_AFTER_REQUIRED',
        );
        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $periodB->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entryB->fresh()->status);
        $this->assertNull($entryB->fresh()->verified_by);
        $this->assertNull($entryB->fresh()->cumulative_volume);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $requestB->fresh()->status);
        $this->assertSame(
            DocumentAttachment::STATUS_SUBMITTED,
            $entryB->attachments()->where('type', 'photo_during')->first()->status,
        );
        $this->assertSame(DailyReport::STATUS_SUBMITTED, $reportB->fresh()->status);
    }

    public function test_cumulative_snapshot_accumulates_across_groups(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 2, ProjectPeriod::STATUS_OPEN);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);
        $item = $this->rabItem($company, $branch, $project);

        $report1 = $this->recordReport($company, $branch, $project, $actor, '2026-02-10', DailyReport::STATUS_SUBMITTED);
        [$period1, $request1, $entries1] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report1,
            '2026-02-01', '2026-02-28',
            [
                ['volume' => '40.0000', 'progress_date' => '2026-02-10', 'include_before' => true],
            ],
        );
        $first = $entries1[0];

        app(ApprovalService::class)->approve($request1->id, $checker->id);

        $this->assertSame('40.0000', $first->fresh()->cumulative_volume);
        $this->assertSame('40.0000', app(ProgressEntryService::class)->physicalPercent($item->id));
        $this->assertSame(DailyReport::STATUS_LOCKED, $report1->fresh()->status);

        $report2 = $this->recordReport($company, $branch, $project, $actor, '2026-03-10', DailyReport::STATUS_SUBMITTED);
        [$period2, $request2, $entries2] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report2,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '25.0000', 'progress_date' => '2026-03-10', 'include_before' => false],
            ],
        );
        $second = $entries2[0];

        app(ApprovalService::class)->approve($request2->id, $checker->id);

        // Grup 1 approve 40 dari 100 -> grup 2 approve 25 -> snapshot
        // grup 2 = 65.0000 dan physicalPercent = 65.0000; snapshot
        // entry lama tidak ditulis ulang.
        $this->assertSame('65.0000', $second->fresh()->cumulative_volume);
        $this->assertSame('40.0000', $first->fresh()->cumulative_volume);
        $this->assertSame('65.0000', app(ProgressEntryService::class)->physicalPercent($item->id));
        $this->assertSame(DailyReport::STATUS_LOCKED, $report2->fresh()->status);
    }

    public function test_final_approval_locks_report_only_when_no_draft_or_submitted_entries_remain(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 2, ProjectPeriod::STATUS_OPEN);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);
        $item = $this->rabItem($company, $branch, $project);

        // Satu laporan menaungi dua entry yang diapprove lewat dua
        // kelompok berbeda (ruling K2): laporan hanya terkunci
        // sesudah finalisasi kedua.
        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);
        [$period1, $request1, $entries1] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report,
            '2026-02-01', '2026-02-28',
            [
                ['volume' => '40.0000', 'progress_date' => '2026-02-10', 'include_before' => true],
            ],
        );
        [$period2, $request2, $entries2] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '25.0000', 'progress_date' => '2026-03-10', 'include_before' => false],
            ],
        );
        $first = $entries1[0];
        $second = $entries2[0];

        app(ApprovalService::class)->approve($request1->id, $checker->id);

        $this->assertSame(ProgressEntry::STATUS_APPROVED, $first->fresh()->status);
        $this->assertSame('40.0000', $first->fresh()->cumulative_volume);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $second->fresh()->status);
        $this->assertNull($second->fresh()->cumulative_volume);
        // K2: entry Submitted lain masih ada pada laporan -> belum Locked.
        $this->assertSame(DailyReport::STATUS_SUBMITTED, $report->fresh()->status);
        $this->assertNull($report->fresh()->locked_at);
        $this->assertSame(0, $this->auditCount(DailyReport::class, $report->id, 'locked'));

        app(ApprovalService::class)->approve($request2->id, $checker->id);

        $this->assertSame(ProgressEntry::STATUS_APPROVED, $second->fresh()->status);
        $this->assertSame('65.0000', $second->fresh()->cumulative_volume);
        $this->assertSame(DailyReport::STATUS_LOCKED, $report->fresh()->status);
        $this->assertSame(1, $this->auditCount(DailyReport::class, $report->id, 'locked'));
    }

    public function test_before_obligation_moves_after_first_group_rejection_and_recovers(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 2, ProjectPeriod::STATUS_OPEN);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);
        $item = $this->rabItem($company, $branch, $project);

        // Entry X terawal lolos submit kelompok-1 (dengan before);
        // entry Y bebas before dan lolos submit kelompok-2 karena X
        // Submitted saat itu.
        $reportFeb = $this->recordReport($company, $branch, $project, $actor, '2026-02-10', DailyReport::STATUS_SUBMITTED);
        [$periodFeb, $requestFeb, $entriesFeb] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $reportFeb,
            '2026-02-01', '2026-02-28',
            [
                ['volume' => '10.0000', 'progress_date' => '2026-02-10', 'include_before' => true],
            ],
        );
        $reportMar = $this->recordReport($company, $branch, $project, $actor, '2026-03-10', DailyReport::STATUS_SUBMITTED);
        [$periodMar, $requestMar, $entriesMar] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $reportMar,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '10.0000', 'progress_date' => '2026-03-10', 'include_before' => false],
            ],
        );
        $entryX = $entriesFeb[0];
        $entryY = $entriesMar[0];

        // Kelompok-1 ditolak -> X kembali Draft lepas kelompok ->
        // kewajiban before pindah ke Y (definisi dinamis K7).
        app(ApprovalService::class)->reject($requestFeb->id, $checker->id, 'Kelompok pertama ditolak.');
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryX->fresh()->status);
        $this->assertNull($entryX->fresh()->opname_period_id);

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($requestMar->id, $checker->id),
            'PROGRESS_PHOTO_BEFORE_REQUIRED',
        );
        $this->assertSame(OpnamePeriod::STATUS_SUBMITTED, $periodMar->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_SUBMITTED, $entryY->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $requestMar->fresh()->status);
        $this->assertSame(
            DocumentAttachment::STATUS_SUBMITTED,
            $entryY->attachments()->where('type', 'photo_during')->first()->status,
        );

        // Recovery: tolak kelompok-2 -> lampirkan before ke Y ->
        // kelompokkan & ajukan ulang -> approve sukses.
        app(ApprovalService::class)->reject($requestMar->id, $checker->id, 'Lengkapi foto before.');
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryY->fresh()->status);
        $this->assertNull($entryY->fresh()->opname_period_id);

        $before = app(ProgressEvidenceService::class)->attachEvidence(
            $entryY->id, 'photo_before', UploadedFile::fake()->image('before.jpg'), $actor,
        );
        $this->assertSame(DocumentAttachment::STATUS_SUBMITTED, $before->status);

        $service->addEntries($periodMar->id, [$entryY->id], $actor);
        $secondRequest = $service->submitForApproval($periodMar->id, $actor);
        app(ApprovalService::class)->approve($secondRequest->id, $checker->id);

        $this->assertSame(OpnamePeriod::STATUS_APPROVED, $periodMar->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_APPROVED, $entryY->fresh()->status);
        $this->assertSame('10.0000', $entryY->fresh()->cumulative_volume);
        $this->assertSame(
            DocumentAttachment::STATUS_APPROVED,
            $entryY->attachments()->where('type', 'photo_before')->first()->status,
        );
        $this->assertSame(DailyReport::STATUS_LOCKED, $reportMar->fresh()->status);
        // X tidak disentuh finalisasi Y.
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryX->fresh()->status);
        $this->assertNull($entryX->fresh()->cumulative_volume);
    }

    public function test_final_approval_of_pending_request_succeeds_after_project_closed(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $service = app(OpnamePeriodService::class);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->recordReport($company, $branch, $project, $actor, '2026-03-05', DailyReport::STATUS_SUBMITTED);

        [$period, $request, $entries] = $this->buildSubmittedGroup(
            $service, $company, $branch, $project, $actor, $item, $report,
            '2026-03-01', '2026-03-31',
            [
                ['volume' => '10.0000', 'progress_date' => '2026-03-05', 'include_before' => true],
            ],
        );
        $entry = $entries[0];

        // Proyek Closed sesudah request Pending: finalisasi mengikuti
        // preseden handler existing (tanpa guard Closed baru di
        // ApprovalService/handler); submit baru pada proyek Closed
        // tetap ditolak Task 4.
        $project->forceFill(['status' => Project::STATUS_CLOSED]);
        $project->saveQuietly();

        app(ApprovalService::class)->approve($request->id, $checker->id);

        $this->assertSame(OpnamePeriod::STATUS_APPROVED, $period->fresh()->status);
        $this->assertSame(ProgressEntry::STATUS_APPROVED, $entry->fresh()->status);
        $this->assertSame('10.0000', $entry->fresh()->cumulative_volume);
        $this->assertSame(DailyReport::STATUS_LOCKED, $report->fresh()->status);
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

    private function recordEntry(Company $company, Branch $branch, Project $project, User $actor, DailyReport $report, RabItem $item, string $volume, string $progressDate): ProgressEntry
    {
        return ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_DRAFT, 'period_volume' => $volume,
            'progress_date' => $progressDate, 'opname_period_id' => null,
        ]);
    }

    /**
     * Bangun kelompok Submitted lewat jalur service resmi Task 4:
     * entry Draft factory + bukti Submitted factory, lalu create
     * kelompok, addEntries, submitForApproval.
     *
     * @param  list<array{volume: string, progress_date: string, include_before: bool}>  $entrySpecs
     * @return array{OpnamePeriod, ApprovalRequest, list<ProgressEntry>}
     */
    private function buildSubmittedGroup(
        OpnamePeriodService $service,
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        RabItem $item,
        DailyReport $report,
        string $periodStart,
        string $periodEnd,
        array $entrySpecs,
    ): array {
        $entries = [];

        foreach ($entrySpecs as $spec) {
            $entry = $this->recordEntry(
                $company,
                $branch,
                $project,
                $actor,
                $report,
                $item,
                $spec['volume'],
                $spec['progress_date'],
            );
            $this->attachCompleteEvidence($entry, $actor, $spec['include_before']);
            $entries[] = $entry;
        }

        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Monthly',
            'period_start' => $periodStart, 'period_end' => $periodEnd,
        ], $actor);
        $service->addEntries($period->id, array_map(
            static fn (ProgressEntry $entry): int => (int) $entry->id,
            $entries,
        ), $actor);
        $request = $service->submitForApproval($period->id, $actor);

        return [$period, $request, $entries];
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

    private function factoryShopDrawing(RabItem $item, User $actor, string $status): DocumentAttachment
    {
        return DocumentAttachment::factory()->create([
            'company_id' => $item->company_id, 'branch_id' => $item->branch_id,
            'project_id' => $item->project_id,
            'attachable_type' => RabItem::class, 'attachable_id' => $item->id,
            'type' => 'shop_drawing', 'status' => $status,
            'uploaded_by' => $actor->id, 'revision_number' => 1,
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
