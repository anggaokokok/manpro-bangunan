<?php

namespace App\Domains\Field\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengelola kelompok opname per periode dan
 * pengajuan approval-nya (Task 4 Tahap 5): header Draft hasil
 * create, pengelompokan entry Draft lewat addEntries/
 * removeEntries, dan submitForApproval sebagai subjek approval
 * `opname_period`. Finalisasi Approved/Rejected (entry Approved,
 * foto wajib Approved, laporan Locked) adalah handler Task 5 —
 * task ini sengaja TIDAK mendaftarkan handler subjek
 * `opname_period`, sehingga keputusan approval yang terjadi
 * sebelum Task 5 hanya menyelesaikan ApprovalRequest tanpa
 * memfinalisasi kelompok/entry (perilaku ApprovalService
 * existing untuk subjek tanpa handler).
 *
 * Semua method memeriksa aktor withinScope strict terhadap
 * proyek/kelompok (`AuthorizationException`) dan proyek tidak
 * Closed (`PROJECT_CLOSED` lewat AssertsProjectNotClosed)
 * sebelum tulis/nomor apa pun. Pembuatan kelompok TIDAK
 * memanggil PeriodLockService::ensureOpen (periode opname
 * adalah rentang, bukan posting — titik periodenya adalah
 * `progress_date` tiap entry pada submit, sesuai kunci brief).
 *
 * create: period_type wajib Weekly|Monthly; period_start/end
 * wajib parse ketat Y-m-d dan start <= end (ValidationException
 * field bersangkutan); overlap dengan kelompok lain proyek yang
 * sama berstatus Draft/Submitted/Approved ditolak
 * `OPNAME_PERIOD_OVERLAP` (Rejected tidak menghalangi, Approved
 * menghalangi selamanya). Validasi penuh selesai sebelum nomor
 * dialokasikan lewat DocumentNumberService::next(...
 * 'opname_period', at: period_start) dalam CompanyContext proyek
 * (protokol P-12: alokasi sebelum transaksi pembuatan), sehingga
 * kegagalan validasi tidak membakar nomor; satu transaksi lalu
 * membuat header Draft.
 *
 * addEntries hanya pada kelompok Draft/Rejected
 * (`OPNAME_PERIOD_NOT_EDITABLE`); daftar id wajib tidak kosong.
 * Per entry, dengan urutan pemeriksaan yang dikunci: ditemukan
 * tanpa trashed, `project_id` sama dengan proyek kelompok
 * (`PROGRESS_ENTRY_PROJECT_MISMATCH`), berstatus Draft dan
 * `opname_period_id` null (`PROGRESS_ENTRY_ALREADY_GROUPED` —
 * termasuk entry yang sudah berada di kelompok ini),
 * laporan induk Submitted (`PROGRESS_REPORT_NOT_SUBMITTED`),
 * `progress_date` di dalam rentang periode
 * (`PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD`), revisi induk RabItem
 * tetap Approved (`RAB_REVISION_NOT_APPROVED`), dan reservasi
 * volume per RabItem termasuk entry kelompok ini tidak
 * melebihi volume RabItem (transaksi terkunci baris RabItem per
 * item yang disentuh, pola ProgressEntryService Task 2). Efek:
 * `opname_period_id` terisi, status entry tetap Draft; entry
 * berpindah kelompok hanya lewat removeEntries dari kelompok
 * sumber (Draft/Rejected) lebih dulu.
 *
 * removeEntries hanya pada kelompok Draft/Rejected; hanya
 * entry Draft milik kelompok ini yang dilepas
 * (`opname_period_id` -> null) — entry asing/tidak ditemukan/
 * non-Draft diabaikan tanpa error parsial dalam satu transaksi.
 *
 * submitForApproval: dari Draft/Rejected sesi pengajuan baru
 * berjalan; dari Submitted method langsung mendelegasikan ke
 * ApprovalService::submit agar guard existing
 * `APPROVAL_ALREADY_PENDING` yang menolak pengajuan kedua
 * (pola persis cabang STATUS_SUBMITTED pada
 * RabRevisionService::submitForApproval); dari Approved ->
 * `OPNAME_PERIOD_NOT_SUBMITTABLE`; kelompok wajib berisi >= 1
 * entry (`OPNAME_PERIOD_EMPTY`). Di dalam satu transaksi
 * terkunci (kelompok lockForUpdate, lalu per item baris RabItem
 * terkunci) urutan pemeriksaan per entry persis kunci brief:
 * revisi tetap Approved (`RAB_REVISION_NOT_APPROVED`) ->
 * ProgressEvidenceService::assertGateSatisfied($entry) (backup,
 * during/after, before-bila-pertama, lalu gate mutu Tahap 6 di
 * dalamnya: QC bila berflag, lab bila berflag, NCR Open tanpa
 * syarat flag)
 * -> ShopDrawingService::assertWorkAllowed($entry->
 * rab_item_id) sebagai langkah pemanggil terpisah sesudah gate,
 * Approved-only (`SHOP_DRAWING_NOT_APPROVED`; tidak
 * masuk kembali ke dalam assertGateSatisfied, ruling fix
 * Task 3) -> PeriodLockService::ensureOpen(..., progress_date)
 * -> reservasi volume kelompok. Reservasi submit memeriksa
 * ulang total tereservasi global per RabItem (Draft + Submitted
 * + Approved, Rejected dan terarsip dikecualikan — definisi
 * Global plan/ruling K3: termasuk entry-entry kelompok ini
 * yang masih Draft) terhadap volume RabItem; melampaui ->
 * `PROGRESS_VOLUME_EXCEEDED` sebelum request dibuat. (Formula
 * Interfaces brief — Approved + Submitted kelompok lain +
 * jumlah kelompok ini — adalah himpunan bagian formula global
 * ini dan berimpit pada semua keadaan yang dapat dicapai lewat
 * penegakan create Task 2 atas definisi yang sama.)
 *
 * Sukses submit: seluruh entry -> Submitted + submitted_at
 * (disimpan TANPA menekan audit observer — baris `updated`
 * generik per entry), kelompok -> Submitted +
 * submitted_by/submitted_at dengan tepat satu audit manual
 * `submitted` pada kelompok (observer generik ditekan), lalu
 * ApprovalService::submit(OpnamePeriod::class, $id,
 * 'opname_period', $actorId) dalam runWith scope kelompok di
 * dalam transaksi yang sama — kegagalan ApprovalService (rantai
 * belum terkonfigurasi / sudah Pending) membatalkan seluruhnya.
 */
class OpnamePeriodService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * Status yang menahan volume pada pemeriksaan reservasi
     * (ruling K3: Draft + Submitted + Approved; Rejected dan
     * terarsip tidak dihitung).
     *
     * @var list<string>
     */
    private const RESERVING_STATUSES = [
        ProgressEntry::STATUS_DRAFT,
        ProgressEntry::STATUS_SUBMITTED,
        ProgressEntry::STATUS_APPROVED,
    ];

    public function __construct(
        private readonly ApprovalService $approvalService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly PeriodLockService $periodLockService,
        private readonly ProgressEvidenceService $progressEvidenceService,
        private readonly ShopDrawingService $shopDrawingService,
    ) {}

    /**
     * Buat kelompok opname Draft untuk satu proyek.
     *
     * @param  array<string, mixed>  $data  Kunci: project_id, period_type, period_start, period_end
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | OPNAME_PERIOD_OVERLAP
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila period_type/tanggal tidak valid atau start > end
     */
    public function create(array $data, User $actor): OpnamePeriod
    {
        $project = $this->resolveProjectForCreate($data, $actor);
        $this->assertProjectNotClosed($project);

        $periodType = $this->requirePeriodType($data['period_type'] ?? null);
        $periodStart = $this->parseDate($data['period_start'] ?? null, 'period_start');
        $periodEnd = $this->parseDate($data['period_end'] ?? null, 'period_end');

        if ($periodStart > $periodEnd) {
            throw ValidationException::withMessages([
                'period_end' => ['Tanggal akhir periode wajib sama dengan atau sesudah tanggal mulai.'],
            ]);
        }

        $this->assertNoOverlap((int) $project->id, $periodStart, $periodEnd, null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Nomor dialokasikan SEBELUM transaksi pembuatan dibuka
        // (P-12) dan sesudah seluruh validasi, sehingga kegagalan
        // validasi tidak membakar nomor. ensureOpen sengaja tidak
        // dipanggil di create (rentang, bukan posting).
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'opname_period',
                at: new DateTimeImmutable($periodStart),
            ),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'number' => $number,
            'period_type' => $periodType,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'status' => OpnamePeriod::STATUS_DRAFT,
            'submitted_by' => null,
            'submitted_at' => null,
            'approved_by' => null,
            'approved_at' => null,
            'rejection_reason' => null,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($attributes, $project, $periodStart, $periodEnd): OpnamePeriod {
                return DB::transaction(function () use ($attributes, $project, $periodStart, $periodEnd): OpnamePeriod {
                    // Pemeriksaan ulang overlap di dalam transaksi
                    // pembuatan (otoritatif terhadap race dua
                    // create konkuren; nomor yang teralokasi pada
                    // kegagalan race diterima pola P-12).
                    $this->assertNoOverlap((int) $project->id, $periodStart, $periodEnd, null);

                    return OpnamePeriod::create($attributes);
                });
            },
        );
    }

    /**
     * Kelompokkan entry Draft ke dalam kelompok opname
     * Draft/Rejected. Status entry tetap Draft.
     *
     * @param  array<int, mixed>  $progressEntryIds
     *
     * @throws AuthorizationException Bila aktor di luar scope strict kelompok
     * @throws DomainException PROJECT_CLOSED | OPNAME_PERIOD_NOT_EDITABLE | PROGRESS_ENTRY_PROJECT_MISMATCH | PROGRESS_ENTRY_ALREADY_GROUPED | PROGRESS_REPORT_NOT_SUBMITTED | PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD | RAB_REVISION_NOT_APPROVED | PROGRESS_VOLUME_EXCEEDED
     * @throws ModelNotFoundException Bila kelompok/entry tidak ada/terarsip
     * @throws ValidationException Bila daftar entry kosong
     */
    public function addEntries(int $opnamePeriodId, array $progressEntryIds, User $actor): OpnamePeriod
    {
        $period = $this->findOpnamePeriod($opnamePeriodId);
        $this->assertWithinStrictScope($actor, $period);
        $this->assertProjectNotClosed($this->findProject((int) $period->project_id));

        $entryIds = $this->normalizeEntryIds($progressEntryIds);

        if ($entryIds === []) {
            throw ValidationException::withMessages([
                'progress_entry_ids' => ['Tak ada entry progres yang dipilih untuk dikelompokkan.'],
            ]);
        }

        return $this->companyContext->runWith(
            (int) $period->company_id,
            $period->branch_id !== null ? (int) $period->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($opnamePeriodId, $entryIds, $actor): OpnamePeriod {
                return DB::transaction(function () use ($opnamePeriodId, $entryIds, $actor): OpnamePeriod {
                    $lockedPeriod = $this->lockOpnamePeriod($opnamePeriodId);
                    $this->assertWithinStrictScope($actor, $lockedPeriod);
                    $this->assertProjectNotClosed($this->findProject((int) $lockedPeriod->project_id));
                    $this->assertEditable($lockedPeriod);

                    $entries = [];

                    foreach ($entryIds as $entryId) {
                        $entries[] = $this->lockProgressEntry($entryId);
                    }

                    $lockedItems = $this->lockRabItemsForEntries($entries);

                    foreach ($entries as $entry) {
                        $this->assertEntryGroupable($lockedPeriod, $entry, $lockedItems);
                    }

                    foreach ($lockedItems as $lockedItem) {
                        $this->assertReservedWithinVolume($lockedItem);
                    }

                    foreach ($entries as $entry) {
                        $entry->opname_period_id = (int) $lockedPeriod->id;
                        $entry->save();
                    }

                    return $lockedPeriod;
                });
            },
        );
    }

    /**
     * Lepaskan entry Draft anggota dari kelompok Draft/Rejected.
     * Entry asing (bukan anggota kelompok ini), tidak ditemukan,
     * atau non-Draft diabaikan tanpa error parsial.
     *
     * @param  array<int, mixed>  $progressEntryIds
     *
     * @throws AuthorizationException Bila aktor di luar scope strict kelompok
     * @throws DomainException PROJECT_CLOSED | OPNAME_PERIOD_NOT_EDITABLE
     * @throws ModelNotFoundException Bila kelompok tidak ada/terarsip
     */
    public function removeEntries(int $opnamePeriodId, array $progressEntryIds, User $actor): OpnamePeriod
    {
        $period = $this->findOpnamePeriod($opnamePeriodId);
        $this->assertWithinStrictScope($actor, $period);
        $this->assertProjectNotClosed($this->findProject((int) $period->project_id));

        $entryIds = $this->normalizeEntryIds($progressEntryIds);

        return $this->companyContext->runWith(
            (int) $period->company_id,
            $period->branch_id !== null ? (int) $period->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($opnamePeriodId, $entryIds, $actor): OpnamePeriod {
                return DB::transaction(function () use ($opnamePeriodId, $entryIds, $actor): OpnamePeriod {
                    $lockedPeriod = $this->lockOpnamePeriod($opnamePeriodId);
                    $this->assertWithinStrictScope($actor, $lockedPeriod);
                    $this->assertProjectNotClosed($this->findProject((int) $lockedPeriod->project_id));
                    $this->assertEditable($lockedPeriod);

                    foreach ($entryIds as $entryId) {
                        $entry = ProgressEntry::query()
                            ->withoutGlobalScopes()
                            ->whereNull('deleted_at')
                            ->lockForUpdate()
                            ->find($entryId);

                        if ($entry === null
                            || (int) $entry->opname_period_id !== (int) $lockedPeriod->id
                            || $entry->status !== ProgressEntry::STATUS_DRAFT) {
                            continue;
                        }

                        $entry->opname_period_id = null;
                        $entry->save();
                    }

                    return $lockedPeriod;
                });
            },
        );
    }

    /**
     * Ajukan kelompok untuk approval subjek `opname_period`.
     * Urutan gate per entry dan semantik cabang status mengikuti
     * docblock class persis (pola RabRevisionService::
     * submitForApproval untuk cabang Submitted).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict kelompok
     * @throws DomainException PROJECT_CLOSED | OPNAME_PERIOD_NOT_SUBMITTABLE | OPNAME_PERIOD_EMPTY | RAB_REVISION_NOT_APPROVED | PROGRESS_BACKUP_REQUIRED | PROGRESS_PHOTO_DURING_REQUIRED | PROGRESS_PHOTO_AFTER_REQUIRED | PROGRESS_PHOTO_BEFORE_REQUIRED | QUALITY_INSPECTION_REJECTED | QUALITY_INSPECTION_REQUIRED | LAB_TEST_FAILED | LAB_TEST_REQUIRED | NONCONFORMANCE_OPEN | SHOP_DRAWING_NOT_APPROVED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | PROGRESS_VOLUME_EXCEEDED | APPROVAL_CHAIN_NOT_CONFIGURED | APPROVAL_ALREADY_PENDING
     * @throws ModelNotFoundException Bila kelompok/proyek tidak ada/terarsip
     */
    public function submitForApproval(int $opnamePeriodId, User $actor): ApprovalRequest
    {
        $period = $this->findOpnamePeriod($opnamePeriodId);
        $this->assertWithinStrictScope($actor, $period);
        $this->assertProjectNotClosed($this->findProject((int) $period->project_id));

        if ($period->status === OpnamePeriod::STATUS_APPROVED) {
            throw new DomainException('OPNAME_PERIOD_NOT_SUBMITTABLE');
        }

        $actorId = (int) $actor->getAuthIdentifier();

        if ($period->status === OpnamePeriod::STATUS_SUBMITTED) {
            return $this->approvalService->submit(OpnamePeriod::class, $opnamePeriodId, 'opname_period', $actorId);
        }

        return $this->companyContext->runWith(
            (int) $period->company_id,
            $period->branch_id !== null ? (int) $period->branch_id : null,
            $actorId,
            function () use ($opnamePeriodId, $actor, $actorId): ApprovalRequest {
                return DB::transaction(function () use ($opnamePeriodId, $actor, $actorId): ApprovalRequest {
                    $locked = $this->lockOpnamePeriod($opnamePeriodId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $lockedProject = $this->findProject((int) $locked->project_id);
                    $this->assertProjectNotClosed($lockedProject);

                    if ($locked->status === OpnamePeriod::STATUS_APPROVED) {
                        throw new DomainException('OPNAME_PERIOD_NOT_SUBMITTABLE');
                    }

                    if ($locked->status === OpnamePeriod::STATUS_SUBMITTED) {
                        return $this->approvalService->submit(OpnamePeriod::class, $opnamePeriodId, 'opname_period', $actorId);
                    }

                    $entries = $this->lockGroupEntries($locked);

                    if ($entries->isEmpty()) {
                        throw new DomainException('OPNAME_PERIOD_EMPTY');
                    }

                    $lockedItems = $this->lockRabItemsForEntries($entries);

                    $this->assertEntryGatesForSubmit($entries, $lockedItems, $lockedProject);

                    foreach ($lockedItems as $lockedItem) {
                        $this->assertReservedWithinVolume($lockedItem);
                    }

                    $submittedAt = now();

                    foreach ($entries as $entry) {
                        $entry->status = ProgressEntry::STATUS_SUBMITTED;
                        $entry->submitted_at = $submittedAt;
                        // Tanpa suppress: baris `updated` generik
                        // observer per entry (Global Constraints).
                        $entry->save();
                    }

                    $beforeStatus = (string) $locked->status;
                    $locked->status = OpnamePeriod::STATUS_SUBMITTED;
                    $locked->submitted_by = $actorId;
                    $locked->submitted_at = $submittedAt;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'submitted', ['status' => $beforeStatus], [
                        'status' => OpnamePeriod::STATUS_SUBMITTED,
                        'submitted_by' => $actorId,
                        'submitted_at' => $submittedAt->format('Y-m-d H:i:s'),
                    ], $actorId);

                    return $this->approvalService->submit(OpnamePeriod::class, $opnamePeriodId, 'opname_period', $actorId);
                });
            },
        );
    }

    /**
     * Pemeriksaan per entry untuk addEntries dengan urutan yang
     * dikunci brief: proyek sama -> Draft & belum berkelompok ->
     * laporan Submitted -> tanggal dalam rentang -> revisi
     * RabItem Approved. (Reservasi volume diperiksa pemanggil
     * sesudah seluruh entry lolos, per item terkunci.)
     *
     * @param  array<int, RabItem>  $lockedItems
     *
     * @throws DomainException PROGRESS_ENTRY_PROJECT_MISMATCH | PROGRESS_ENTRY_ALREADY_GROUPED | PROGRESS_REPORT_NOT_SUBMITTED | PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD | RAB_REVISION_NOT_APPROVED
     */
    private function assertEntryGroupable(OpnamePeriod $period, ProgressEntry $entry, array $lockedItems): void
    {
        if ((int) $entry->project_id !== (int) $period->project_id) {
            throw new DomainException('PROGRESS_ENTRY_PROJECT_MISMATCH');
        }

        if ($entry->status !== ProgressEntry::STATUS_DRAFT || $entry->opname_period_id !== null) {
            throw new DomainException('PROGRESS_ENTRY_ALREADY_GROUPED');
        }

        $report = $this->findDailyReport($entry);

        if ($report === null || $report->status !== DailyReport::STATUS_SUBMITTED) {
            throw new DomainException('PROGRESS_REPORT_NOT_SUBMITTED');
        }

        $progressDate = $entry->progress_date->format('Y-m-d');

        if ($progressDate < $period->period_start->format('Y-m-d')
            || $progressDate > $period->period_end->format('Y-m-d')) {
            throw new DomainException('PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD');
        }

        $this->assertRevisionApprovedForItem($lockedItems[(int) $entry->rab_item_id]);
    }

    /**
     * Urutan gate submit per entry persis kunci brief: revisi
     * tetap Approved -> bukti foto/backup + gate mutu Tahap 6
     * (assertGateSatisfied: QC, lab bila berflag, lalu NCR Open
     * tanpa syarat flag)
     * -> shop drawing Approved-only (assertWorkAllowed, langkah
     * pemanggil terpisah) -> ensureOpen(progress_date).
     * Reservasi volume diperiksa pemanggil sesudah loop ini,
     * per item terkunci.
     *
     * @param  iterable<ProgressEntry>  $entries
     * @param  array<int, RabItem>  $lockedItems
     *
     * @throws DomainException RAB_REVISION_NOT_APPROVED | PROGRESS_*_REQUIRED | QUALITY_INSPECTION_REJECTED | QUALITY_INSPECTION_REQUIRED | LAB_TEST_FAILED | LAB_TEST_REQUIRED | NONCONFORMANCE_OPEN | SHOP_DRAWING_NOT_APPROVED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     */
    private function assertEntryGatesForSubmit(iterable $entries, array $lockedItems, Project $project): void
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
     * Fail-closed reservasi global (ruling K3): total volume
     * entry Draft + Submitted + Approved untuk RabItem
     * terkunci (tanpa trashed) tidak boleh melampaui volume
     * item (bccomp skala 4). Pada addEntries kandidat sudah
     * Draft sehingga terhitung; pada submit entry kelompok ini
     * masih Draft sehingga terhitung — definisi yang sama di
     * kedua titik. Wajib dipanggil sesudah baris RabItem
     * terkunci di dalam transaksi yang sama.
     *
     * @throws DomainException PROGRESS_VOLUME_EXCEEDED
     */
    private function assertReservedWithinVolume(RabItem $lockedItem): void
    {
        $reserved = $this->reservedVolume((int) $lockedItem->id);
        $volume = bcadd((string) ($lockedItem->volume ?? '0'), '0', 4);

        if (bccomp($reserved, $volume, 4) > 0) {
            throw new DomainException('PROGRESS_VOLUME_EXCEEDED');
        }
    }

    /**
     * Jumlah volume tereservasi untuk satu RabItem (status
     * Draft/Submitted/Approved per ruling K3), bcmath skala 4.
     */
    private function reservedVolume(int $rabItemId): string
    {
        $volumes = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', $rabItemId)
            ->whereIn('status', self::RESERVING_STATUSES)
            ->pluck('period_volume');

        $total = '0.0000';

        foreach ($volumes as $volume) {
            $total = bcadd($total, (string) $volume, 4);
        }

        return $total;
    }

    /**
     * Revisi induk item wajib Approved; revisi Draft/Submitted/
     * Rejected/Superseded/hilang-terarsip ditolak dengan kode
     * yang sama (pola ProgressEntryService).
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
     * Overlap ditolak bila ada kelompok lain proyek yang sama
     * berstatus Draft/Submitted/Approved (tanpa trashed) dengan
     * rentang tumpang tindih; Rejected tidak menghalangi.
     *
     * @throws DomainException OPNAME_PERIOD_OVERLAP
     */
    private function assertNoOverlap(int $projectId, string $periodStart, string $periodEnd, ?int $excludePeriodId): void
    {
        $overlap = OpnamePeriod::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->whereIn('status', [
                OpnamePeriod::STATUS_DRAFT,
                OpnamePeriod::STATUS_SUBMITTED,
                OpnamePeriod::STATUS_APPROVED,
            ])
            ->whereDate('period_start', '<=', $periodEnd)
            ->whereDate('period_end', '>=', $periodStart)
            ->when($excludePeriodId !== null, static fn ($query) => $query->whereKeyNot($excludePeriodId))
            ->exists();

        if ($overlap) {
            throw new DomainException('OPNAME_PERIOD_OVERLAP');
        }
    }

    /**
     * @throws DomainException OPNAME_PERIOD_NOT_EDITABLE
     */
    private function assertEditable(OpnamePeriod $period): void
    {
        if (! in_array($period->status, [
            OpnamePeriod::STATUS_DRAFT,
            OpnamePeriod::STATUS_REJECTED,
        ], true)) {
            throw new DomainException('OPNAME_PERIOD_NOT_EDITABLE');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveProjectForCreate(array $data, User $actor): Project
    {
        if (! array_key_exists('project_id', $data) || $data['project_id'] === null || $data['project_id'] === '') {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib diisi.'],
            ]);
        }

        $project = $this->findProject((int) $data['project_id']);
        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * @throws ValidationException field period_type
     */
    private function requirePeriodType(mixed $value): string
    {
        if ($value === OpnamePeriod::PERIOD_TYPE_WEEKLY || $value === OpnamePeriod::PERIOD_TYPE_MONTHLY) {
            return $value;
        }

        throw ValidationException::withMessages([
            'period_type' => ['Jenis periode wajib Weekly atau Monthly.'],
        ]);
    }

    /**
     * Normalisasi daftar id entry: id positif saja, ter-dedupe
     * dengan urutan kemunculan pertama dipertahankan.
     *
     * @param  array<int, mixed>  $progressEntryIds
     * @return list<int>
     */
    private function normalizeEntryIds(array $progressEntryIds): array
    {
        $ids = [];
        $seen = [];

        foreach ($progressEntryIds as $value) {
            $id = $this->positiveId($value);

            if ($id === null || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * Id positif dari nilai mixed (int, float integral, atau
     * string numerik); selain itu null. Menghindari cast senyap
     * nilai non-numerik menjadi 0.
     */
    private function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value
            && $value > 0 && $value <= (float) PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $id = (int) trim($value);

            return $id > 0 ? $id : null;
        }

        return null;
    }

    /**
     * Parse ketat Y-m-d pola ScheduleService::parseDate:
     * createFromFormat '!Y-m-d' + round-trip; tanggal kalender
     * tidak nyata (2026-02-30) ditolak, bukan rollover.
     *
     * @throws ValidationException field yang diberikan
     */
    private function parseDate(mixed $value, string $field): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

            if ($parsed !== false && $parsed->format('Y-m-d') === $trimmed) {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => ['Tanggal harus berformat Y-m-d.'],
        ]);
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
     * Ambil satu entry terkunci (addEntries). Wajib dipanggil di
     * dalam DB::transaction; entry tidak ditemukan/terarsip ->
     * ModelNotFoundException.
     */
    private function lockProgressEntry(int $progressEntryId): ProgressEntry
    {
        /** @var ProgressEntry */
        return ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($progressEntryId);
    }

    /**
     * Entry anggota kelompok terkunci terurut id (submit).
     * Wajib dipanggil di dalam DB::transaction.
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
     * Laporan induk entry tanpa global scope/trashed; null bila
     * hilang/terarsip (diperlakukan fail-closed oleh pemanggil).
     */
    private function findDailyReport(ProgressEntry $entry): ?DailyReport
    {
        return DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($entry->daily_report_id);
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

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada kelompok opname.');
        }
    }

    /**
     * Tulis satu baris audit domain yang ter-scope
     * company/branch kelompok dan beraktor $actorId, apa pun
     * CompanyContext pemanggil saat ini (pola DailyReportService).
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
