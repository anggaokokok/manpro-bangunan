<?php

namespace App\Domains\Field\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Finalisasi keputusan approval kelompok opname (Task 5 Tahap 5):
 * satu-satunya jalur kelompok Submitted -> Approved|Rejected
 * sesudah ApprovalService memutuskan request `opname_period`.
 * Hanya dipanggil handler `OpnamePeriodApprovalHandler` dari
 * dalam transaksi keputusan ApprovalService — otorisasi aktor
 * (maker != checker, scope strict, peran/delegasi, ruling P-26)
 * tetap milik ApprovalService dan service ini tidak mengulanginya
 * sebagai gerbang terpisah.
 *
 * markApprovedByApproval memuat kelompok terkunci lockForUpdate
 * (wajib Submitted else `OPNAME_PERIOD_NOT_SUBMITTED`) lalu
 * memeriksa ulang final persis submit Task 4 dalam transaksi
 * yang sama SEBELUM efek apa pun: per entry revisi induk RabItem
 * tetap Approved (`RAB_REVISION_NOT_APPROVED`) ->
 * ProgressEvidenceService::assertGateSatisfied (gate bukti
 * foto/backup + gate mutu Tahap 6 di dalamnya: QC bila
 * berflag, lab bila berflag, NCR Open tanpa syarat flag)
 * -> ShopDrawingService::assertWorkAllowed langkah pemanggil
 * terpisah -> PeriodLockService::ensureOpen(progress_date)
 * (keputusan plan Tahap 5: ensureOpen pada posting termasuk
 * final approval) -> reservasi Approved sebelumnya + kelompok
 * ini <= volume per RabItem dengan baris RabItem terkunci
 * (`PROGRESS_VOLUME_EXCEEDED`, bcmath skala 4). Kegagalan gate
 * mana pun membatalkan finalisasi utuh (rollback keputusan
 * ApprovalService) tanpa entry/foto/laporan setengah berubah.
 *
 * Efek berurutan dalam transaksi yang sama (runWith scope
 * kelompok/aktor untuk audit dan markApproved attachment):
 * kelompok -> Approved + approved_by/approved_at +
 * rejection_reason null dengan tepat satu audit manual
 * `approved` (observer generik kelompok ditekan); per entry ->
 * Approved + verified_by aktor + approved_at +
 * cumulative_volume snapshot (kumulatif Approved sebelumnya +
 * jumlah entry kelompok ini untuk RabItem yang sama sampai
 * entry ini menurut urutan `(created_at, id)`, bcmath skala 4;
 * entry Approved lama tidak ditulis ulang), disimpan tanpa
 * menekan audit observer sehingga baris `updated` generik per
 * entry tercatat; foto yang disyaratkan -> Approved lewat
 * ProgressEvidenceService::markRequiredPhotosApproved (hanya
 * attachment Submitted yang disentuh — attachment Draft tidak
 * disubmitkan diam-diam di sini).
 *
 * Penguncian DailyReport KONDISIONAL (ruling K2): setiap
 * DailyReport unik yang menaungi entry kelompok hanya
 * di-lockByApprovedProgress bila sesudah finalisasi ini tidak
 * ada lagi ProgressEntry Draft/Submitted pada laporan itu.
 * Pemeriksaan sisa entry dilakukan di dalam transaksi finalisasi
 * yang sama sesudah entry kelompok disimpan Approved (bukan
 * mengandalkan urutan tabel); bila laporan sudah Locked,
 * lockByApprovedProgress sendiri no-op tanpa audit kedua.
 *
 * markRejectedByApproval: kelompok wajib Submitted; alasan wajib
 * tidak kosong else ValidationException field `rejection_reason`
 * (backstop — ApprovalService::reject sudah menolak alasan
 * kosong lebih dulu). Efek: kelompok -> Rejected +
 * rejection_reason dengan tepat satu audit manual `rejected`;
 * per entry -> Draft + opname_period_id null + submitted_at null
 * (lepas kelompok dan dapat dikelompokkan ulang, termasuk ke
 * kelompok Rejected yang sama lewat addEntries Task 4); foto
 * tidak disentuh (tetap Submitted) dan DailyReport tidak
 * di-lock.
 *
 * Proyek Closed TIDAK diperiksa di sini: finalisasi dari request
 * yang sudah Pending sebelum proyek Closed mengikuti preseden
 * handler existing (ApprovalService tidak mengarang guard Closed
 * baru; submit baru pada proyek Closed tetap ditolak Task 4).
 */
class OpnamePeriodApprovalService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly DailyReportService $dailyReportService,
        private readonly PeriodLockService $periodLockService,
        private readonly ProgressEvidenceService $progressEvidenceService,
        private readonly ShopDrawingService $shopDrawingService,
    ) {}

    /**
     * Finalisasi approval: kelompok + entry menjadi Approved,
     * foto wajib Approved, laporan terkait terkunci kondisional.
     *
     * @throws DomainException OPNAME_PERIOD_NOT_SUBMITTED | RAB_REVISION_NOT_APPROVED | PROGRESS_BACKUP_REQUIRED | PROGRESS_PHOTO_DURING_REQUIRED | PROGRESS_PHOTO_AFTER_REQUIRED | PROGRESS_PHOTO_BEFORE_REQUIRED | QUALITY_INSPECTION_REJECTED | QUALITY_INSPECTION_REQUIRED | LAB_TEST_FAILED | LAB_TEST_REQUIRED | NONCONFORMANCE_OPEN | SHOP_DRAWING_NOT_APPROVED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | PROGRESS_VOLUME_EXCEEDED
     * @throws ModelNotFoundException Bila kelompok/proyek tidak ada/terarsip
     */
    public function markApprovedByApproval(ApprovalRequest $request, int $actorId): void
    {
        $period = $this->findOpnamePeriod((int) $request->subject_id);

        $this->companyContext->runWith(
            (int) $period->company_id,
            $period->branch_id !== null ? (int) $period->branch_id : null,
            $actorId,
            function () use ($request, $actorId): void {
                DB::transaction(function () use ($request, $actorId): void {
                    $locked = $this->lockOpnamePeriod((int) $request->subject_id);
                    $this->assertSubmitted($locked);

                    $entries = $this->lockGroupEntries($locked);
                    $lockedItems = $this->lockRabItemsForEntries($entries);
                    $project = $this->findProject((int) $locked->project_id);

                    $this->assertEntryGatesForFinal($entries, $lockedItems, $project);

                    // Basis kumulatif Approved SEBELUM finalisasi ini
                    // dihitung sekali sebelum efek apa pun: snapshot
                    // dan reservasi final memakai basis yang sama.
                    $approvedBase = $this->approvedVolumesBefore($lockedItems);
                    $groupVolumes = $this->groupVolumesPerItem($entries);

                    foreach ($lockedItems as $lockedItem) {
                        $this->assertApprovedPlusGroupWithinVolume(
                            $lockedItem,
                            $approvedBase[(int) $lockedItem->id],
                            $groupVolumes[(int) $lockedItem->id] ?? '0.0000',
                        );
                    }

                    $snapshots = $this->cumulativeSnapshots($entries, $approvedBase);

                    $approvedAt = now();
                    $beforeStatus = (string) $locked->status;
                    $locked->status = OpnamePeriod::STATUS_APPROVED;
                    $locked->approved_by = $actorId;
                    $locked->approved_at = $approvedAt;
                    $locked->rejection_reason = null;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'approved', ['status' => $beforeStatus], [
                        'status' => OpnamePeriod::STATUS_APPROVED,
                        'approved_by' => $actorId,
                        'approved_at' => $approvedAt->format('Y-m-d H:i:s'),
                    ], $actorId);

                    foreach ($entries as $entry) {
                        $entry->status = ProgressEntry::STATUS_APPROVED;
                        $entry->verified_by = $actorId;
                        $entry->approved_at = $approvedAt;
                        $entry->cumulative_volume = $snapshots[(int) $entry->id];
                        // Tanpa suppress: baris `updated` generik
                        // observer per entry (Global Constraints).
                        $entry->save();

                        $this->progressEvidenceService->markRequiredPhotosApproved($entry, $actorId);
                    }

                    $this->lockReportsWithoutRemainingEntries($entries, $actorId);
                });
            },
        );
    }

    /**
     * Finalisasi penolakan: kelompok -> Rejected, entry kembali
     * Draft dan lepas kelompok; foto dan laporan tidak disentuh.
     *
     * @throws DomainException OPNAME_PERIOD_NOT_SUBMITTED
     * @throws ModelNotFoundException Bila kelompok tidak ada/terarsip
     * @throws ValidationException Bila alasan kosong (field rejection_reason)
     */
    public function markRejectedByApproval(ApprovalRequest $request, int $actorId, string $reason): void
    {
        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $period = $this->findOpnamePeriod((int) $request->subject_id);

        $this->companyContext->runWith(
            (int) $period->company_id,
            $period->branch_id !== null ? (int) $period->branch_id : null,
            $actorId,
            function () use ($request, $actorId, $trimmedReason): void {
                DB::transaction(function () use ($request, $actorId, $trimmedReason): void {
                    $locked = $this->lockOpnamePeriod((int) $request->subject_id);
                    $this->assertSubmitted($locked);

                    $entries = $this->lockGroupEntries($locked);

                    $beforeStatus = (string) $locked->status;
                    $locked->status = OpnamePeriod::STATUS_REJECTED;
                    $locked->rejection_reason = $trimmedReason;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'rejected', ['status' => $beforeStatus], [
                        'status' => OpnamePeriod::STATUS_REJECTED,
                        'rejection_reason' => $trimmedReason,
                    ], $actorId);

                    foreach ($entries as $entry) {
                        $entry->status = ProgressEntry::STATUS_DRAFT;
                        $entry->opname_period_id = null;
                        $entry->submitted_at = null;
                        // Tanpa suppress: baris `updated` generik
                        // observer per entry.
                        $entry->save();
                    }
                });
            },
        );
    }

    /**
     * Urutan gate final per entry persis kunci brief: revisi tetap
     * Approved -> bukti foto/backup + gate mutu Tahap 6
     * (assertGateSatisfied: QC, lab bila berflag, lalu NCR Open
     * tanpa syarat flag) -> shop
     * drawing Approved-only (assertWorkAllowed) ->
     * ensureOpen(progress_date). Reservasi Approved + kelompok
     * diperiksa pemanggil sesudah loop ini, per item terkunci.
     *
     * @param  iterable<ProgressEntry>  $entries
     * @param  array<int, RabItem>  $lockedItems
     *
     * @throws DomainException RAB_REVISION_NOT_APPROVED | PROGRESS_*_REQUIRED | QUALITY_INSPECTION_REJECTED | QUALITY_INSPECTION_REQUIRED | LAB_TEST_FAILED | LAB_TEST_REQUIRED | NONCONFORMANCE_OPEN | SHOP_DRAWING_NOT_APPROVED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     */
    private function assertEntryGatesForFinal(iterable $entries, array $lockedItems, Project $project): void
    {
        foreach ($entries as $entry) {
            $this->assertRevisionApprovedForItem($lockedItems[(int) $entry->rab_item_id]);

            $this->progressEvidenceService->assertGateSatisfied($entry);

            $this->shopDrawingService->assertWorkAllowed((int) $entry->rab_item_id);

            $this->periodLockService->ensureOpen(
                (int) $project->company_id,
                $project->branch_id !== null ? (int) $project->branch_id : null,
                (int) $project->id,
                new DateTimeImmutable($entry->progress_date->format('Y-m-d')),
            );
        }
    }

    /**
     * Reservasi final brief: Approved sebelumnya + jumlah
     * kelompok ini tidak boleh melampaui volume RabItem
     * terkunci (bccomp skala 4). Wajib dipanggil sebelum efek
     * apa pun dengan baris item sudah terkunci.
     *
     * @throws DomainException PROGRESS_VOLUME_EXCEEDED
     */
    private function assertApprovedPlusGroupWithinVolume(RabItem $lockedItem, string $approvedBefore, string $groupVolume): void
    {
        $volume = bcadd((string) ($lockedItem->volume ?? '0'), '0', 4);

        if (bccomp(bcadd($approvedBefore, $groupVolume, 4), $volume, 4) > 0) {
            throw new DomainException('PROGRESS_VOLUME_EXCEEDED');
        }
    }

    /**
     * Snapshot kumulatif per entry kelompok: basis Approved
     * sebelumnya per RabItem ditambah volume entry kelompok ini
     * (untuk RabItem yang sama) sampai entry tersebut menurut
     * urutan `(created_at, id)`, bcmath skala 4.
     *
     * @param  iterable<ProgressEntry>  $entries  Terurut (created_at, id)
     * @param  array<int, string>  $approvedBase  Per id RabItem
     * @return array<int, string> Per id entry
     */
    private function cumulativeSnapshots(iterable $entries, array $approvedBase): array
    {
        $running = $approvedBase;
        $snapshots = [];

        foreach ($entries as $entry) {
            $itemId = (int) $entry->rab_item_id;
            $running[$itemId] = bcadd($running[$itemId] ?? '0.0000', (string) $entry->period_volume, 4);
            $snapshots[(int) $entry->id] = $running[$itemId];
        }

        return $snapshots;
    }

    /**
     * Jumlah volume entry Approved sebelumnya per RabItem
     * terkunci (kelompok ini masih Submitted saat dihitung
     * sehingga tidak ikut basis), bcmath skala 4.
     *
     * @param  array<int, RabItem>  $lockedItems
     * @return array<int, string> Per id RabItem
     */
    private function approvedVolumesBefore(array $lockedItems): array
    {
        $totals = [];

        foreach ($lockedItems as $itemId => $lockedItem) {
            $volumes = ProgressEntry::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('rab_item_id', (int) $lockedItem->id)
                ->where('status', ProgressEntry::STATUS_APPROVED)
                ->pluck('period_volume');

            $total = '0.0000';

            foreach ($volumes as $volume) {
                $total = bcadd($total, (string) $volume, 4);
            }

            $totals[(int) $itemId] = $total;
        }

        return $totals;
    }

    /**
     * Jumlah volume kelompok ini per RabItem, bcmath skala 4.
     *
     * @param  iterable<ProgressEntry>  $entries
     * @return array<int, string> Per id RabItem
     */
    private function groupVolumesPerItem(iterable $entries): array
    {
        $totals = [];

        foreach ($entries as $entry) {
            $itemId = (int) $entry->rab_item_id;
            $totals[$itemId] = bcadd($totals[$itemId] ?? '0.0000', (string) $entry->period_volume, 4);
        }

        return $totals;
    }

    /**
     * Kunci kondisional ruling K2: untuk setiap DailyReport unik
     * (terurut id), baris laporan dikunci lebih dulu dalam
     * transaksi finalisasi yang sama, lalu hanya bila tidak ada
     * lagi entry Draft/Submitted pada laporan itu sesudah
     * finalisasi ini (entry kelompok sudah disimpan Approved)
     * laporan di-lockByApprovedProgress — no-op aman bila sudah
     * Locked.
     *
     * @param  iterable<ProgressEntry>  $entries
     */
    private function lockReportsWithoutRemainingEntries(iterable $entries, int $actorId): void
    {
        $reportIds = [];

        foreach ($entries as $entry) {
            $reportIds[(int) $entry->daily_report_id] = true;
        }

        $sortedReportIds = array_keys($reportIds);
        sort($sortedReportIds);

        foreach ($sortedReportIds as $reportId) {
            $this->lockDailyReport($reportId);

            if ($this->hasRemainingDraftOrSubmittedEntry($reportId)) {
                continue;
            }

            $this->dailyReportService->lockByApprovedProgress($reportId, $actorId);
        }
    }

    private function hasRemainingDraftOrSubmittedEntry(int $dailyReportId): bool
    {
        return ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('daily_report_id', $dailyReportId)
            ->whereIn('status', [
                ProgressEntry::STATUS_DRAFT,
                ProgressEntry::STATUS_SUBMITTED,
            ])
            ->exists();
    }

    /**
     * Revisi induk item wajib Approved; revisi Draft/Submitted/
     * Rejected/Superseded/hilang-terarsip ditolak dengan kode
     * yang sama (pola OpnamePeriodService Task 4).
     *
     * @throws DomainException RAB_REVISION_NOT_APPROVED
     */
    private function assertRevisionApprovedForItem(RabItem $item): void
    {
        $revision = RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($item->rab_revision_id);

        if ($revision === null || $revision->status !== RabRevision::STATUS_APPROVED) {
            throw new DomainException('RAB_REVISION_NOT_APPROVED');
        }
    }

    /**
     * @throws DomainException OPNAME_PERIOD_NOT_SUBMITTED
     */
    private function assertSubmitted(OpnamePeriod $period): void
    {
        if ($period->status !== OpnamePeriod::STATUS_SUBMITTED) {
            throw new DomainException('OPNAME_PERIOD_NOT_SUBMITTED');
        }
    }

    private function findOpnamePeriod(int $opnamePeriodId): OpnamePeriod
    {
        return OpnamePeriod::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($opnamePeriodId);
    }

    /**
     * Ambil satu kelompok terkunci. Wajib dipanggil di dalam
     * DB::transaction.
     */
    private function lockOpnamePeriod(int $opnamePeriodId): OpnamePeriod
    {
        /** @var OpnamePeriod */
        return OpnamePeriod::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($opnamePeriodId);
    }

    /**
     * Entry anggota kelompok terkunci menurut urutan snapshot
     * brief `(created_at, id)`. Wajib dipanggil di dalam
     * DB::transaction.
     *
     * @return Collection<int, ProgressEntry>
     */
    private function lockGroupEntries(OpnamePeriod $period): Collection
    {
        return ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('opname_period_id', (int) $period->id)
            ->lockForUpdate()
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Kunci baris RabItem berbeda yang disentuh entry-entry
     * (terurut id item untuk urutan kunci deterministik),
     * dipetakan per id item. Wajib dipanggil di dalam
     * DB::transaction, sesudah kunci kelompok/entry.
     *
     * @param  iterable<ProgressEntry>  $entries
     * @return array<int, RabItem>
     */
    private function lockRabItemsForEntries(iterable $entries): array
    {
        $itemIds = [];

        foreach ($entries as $entry) {
            $itemIds[(int) $entry->rab_item_id] = true;
        }

        $sortedItemIds = array_keys($itemIds);
        sort($sortedItemIds);

        $lockedItems = [];

        foreach ($sortedItemIds as $itemId) {
            /** @var RabItem $lockedItem */
            $lockedItem = RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->findOrFail($itemId);
            $lockedItems[$itemId] = $lockedItem;
        }

        return $lockedItems;
    }

    /**
     * Ambil satu laporan terkunci untuk serialisasi pemeriksaan
     * K2. Wajib dipanggil di dalam DB::transaction.
     */
    private function lockDailyReport(int $dailyReportId): DailyReport
    {
        /** @var DailyReport */
        return DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($dailyReportId);
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak proyek terarsip (ModelNotFound).
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * Tulis satu baris audit domain yang ter-scope
     * company/branch kelompok dan beraktor $actorId, apa pun
     * CompanyContext pemanggil saat ini (pola OpnamePeriodService).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(OpnamePeriod $period, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $period->company_id,
            $period->branch_id !== null ? (int) $period->branch_id : null,
            $actorId,
            function () use ($period, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    OpnamePeriod::class,
                    (int) $period->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
