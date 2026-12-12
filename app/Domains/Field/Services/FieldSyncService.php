<?php

namespace App\Domains\Field\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Jembatan sinkronisasi offline lapangan (Task 6 Tahap 5):
 * satu item antrean offline menjadi satu DailyReport beserta
 * seluruh isi dan berkasnya dalam satu transaksi per item —
 * selalu Draft, tidak pernah auto-submit/approve, tidak pernah
 * menduplikasi saat replay, tidak pernah menimpa saat konflik.
 * Pembuatan selalu lewat service kanonis Task 1–3
 * (DailyReportService::create dengan client_uuid wajib,
 * ProgressEntryService::create, ProgressEvidenceService::
 * attachEvidence); service ini tidak menulis model lapangan
 * langsung dan tidak memanggil submit/approval mana pun.
 *
 * Semantik per item (kontrak brief, urutan persis):
 * 1. client_uuid wajib UUID; tanpa itu hasil conflict
 *    SYNC_CLIENT_UUID_INVALID tanpa baris konflik (tidak ada
 *    kunci identitas untuk disimpan).
 * 2. Replay: DailyReport se-(company_id, client_uuid) sudah
 *    ada (lookup tanpa global scope, ruling K4). Baris
 *    ter-soft-delete BUKAN replay sukses: UUID yang sudah
 *    terpakai sebagai konflik SYNC_CLIENT_UUID_TRASHED untuk
 *    koreksi manual — tidak ada create baru, tidak resurrect.
 *    UUID yang sama lintas-company adalah item berbeda
 *    (unique komposit); replay milik company lain dari sudut
 *    aktor tercatat sebagai konflik SYNC_CLIENT_UUID_FOREIGN
 *    atas company aktor bila proyek item sendiri menunjuk
 *    company pemilik replay. Unique-violation saat create
 *    (race dua sync konkuren) tertangkap dan diperlakukan
 *    sebagai replay setelah muat ulang baris existing.
 * 3. Detektor konflik sebelum create apa pun (asimetri sadar
 *    terhadap Draft online): proyek ditemukan tanpa trashed,
 *    aktor withinScope strict, proyek tidak Closed,
 *    ensureOpen(report_date) dan ensureOpen(progress_date)
 *    setiap entry, revisi RabItem Approved,
 *    ShopDrawingService::assertWorkAllowed per entry, dan
 *    agregasi volume intra-payload (ruling K9): volume per
 *    RabItem dijumlahkan dari seluruh entry item ini ditambah
 *    reservasi existing Draft+Submitted+Approved (pola K3);
 *    total melampaui volume RabItem = konflik
 *    PROGRESS_VOLUME_EXCEEDED tanpa tulisan parsial. Periode
 *    Closed/undefined membuat item masuk antrean konflik,
 *    bukan menolak batch dan bukan membuat Draft yang tak
 *    akan pernah bisa disubmit; item lain yang sah tetap
 *    diproses (transaksi per item).
 * 4. Create lewat service kanonis dalam satu DB::transaction
 *    per item; berkas disimpan server-side lewat
 *    attachEvidence (storeFile -> attach) — path/nama klien
 *    tidak pernah menjadi kunci. Kunci kanonis yang lahir di
 *    item ini ditampung dari hasil attachEvidence; bila
 *    langkah mana pun gagal, transaksi item rollback dan
 *    kunci-kunci itu dihapus sesudah rollback (pola Task 3;
 *    jendela orphan bila submit lampiran gagal sesudah
 *    attach diterima mengikuti protokol P-12 existing).
 * 5. Konflik: exception domain/validasi/otorisasi pada
 *    langkah 3–4 dicatat sebagai FieldSyncConflict Open
 *    dalam transaksi terpisah sesudah rollback — bila dibuat
 *    di dalam transaksi item yang melempar, rollback ikut
 *    menghapusnya (ruling K13) — dengan reason_code dari
 *    exception dan ringkasan payload tanpa isi berkas.
 *    Pencatatannya upsert stage-aware atas identitas
 *    komposit (fix round 1/5): baris yang sama diperbarui
 *    menjadi kegagalan terbaru dan dibuka kembali Open
 *    (resolved_by/resolved_at/deleted_at dikosongkan), tidak
 *    pernah baris kedua untuk kegagalan ulang.
 *
 * resolveConflict hanya menandai Open -> Resolved (baris
 * konflik wajib Open, selain itu SYNC_CONFLICT_NOT_OPEN;
 * aktor strict terhadap record; tepat satu audit manual
 * `resolved`). Koreksi data adalah pekerjaan manusia lewat
 * resource biasa atau antrean PWA baru (UUID baru).
 */
class FieldSyncService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * Urutan lampiran bukti per entry mengikuti brief:
     * backup, before, during, after.
     *
     * @var list<string>
     */
    private const EVIDENCE_TYPES = [
        'backup_quantity',
        'photo_before',
        'photo_during',
        'photo_after',
    ];

    /**
     * Status yang menahan volume pada reservasi existing
     * agregasi intra-payload (ruling K3: Draft+Submitted+
     * Approved).
     *
     * @var list<string>
     */
    private const RESERVING_STATUSES = [
        ProgressEntry::STATUS_DRAFT,
        ProgressEntry::STATUS_SUBMITTED,
        ProgressEntry::STATUS_APPROVED,
    ];

    public function __construct(
        private readonly DailyReportService $dailyReportService,
        private readonly ProgressEntryService $progressEntryService,
        private readonly ProgressEvidenceService $progressEvidenceService,
        private readonly PeriodLockService $periodLockService,
        private readonly ShopDrawingService $shopDrawingService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Sinkronkan satu batch item offline; kegagalan per item
     * bukan kegagalan HTTP — hasil selalu list per item sesuai
     * kontrak respons controller.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{client_uuid: ?string, status: string, daily_report_id: ?int, progress_entry_ids: array<string, int>, reason: ?string}>
     */
    public function syncBatch(array $items, User $actor): array
    {
        $results = [];

        foreach (array_values($items) as $item) {
            $results[] = $this->syncItem(is_array($item) ? $item : [], $actor);
        }

        return $results;
    }

    /**
     * Tandai konflik Open menjadi Resolved. Hanya penandaan:
     * tidak membuat/mengubah data lapangan apa pun.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict record
     * @throws DomainException SYNC_CONFLICT_NOT_OPEN Bila konflik tidak Open
     * @throws ModelNotFoundException Bila konflik tidak ditemukan/terarsip
     */
    public function resolveConflict(int $conflictId, User $actor): FieldSyncConflict
    {
        return DB::transaction(function () use ($conflictId, $actor): FieldSyncConflict {
            /** @var FieldSyncConflict $conflict */
            $conflict = FieldSyncConflict::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->findOrFail($conflictId);

            $this->assertWithinStrictScope($actor, $conflict);

            if ($conflict->status !== FieldSyncConflict::STATUS_OPEN) {
                throw new DomainException('SYNC_CONFLICT_NOT_OPEN');
            }

            $conflict->status = FieldSyncConflict::STATUS_RESOLVED;
            $conflict->resolved_by = (int) $actor->getAuthIdentifier();
            $conflict->resolved_at = now();
            $conflict->suppressNextAuditLog();
            $conflict->save();

            $this->writeAudit($conflict, 'resolved', [
                'status' => FieldSyncConflict::STATUS_OPEN,
            ], [
                'status' => FieldSyncConflict::STATUS_RESOLVED,
                'resolved_by' => (int) $conflict->resolved_by,
                'resolved_at' => $conflict->resolved_at->format('Y-m-d H:i:s'),
            ], (int) $actor->getAuthIdentifier());

            return $conflict;
        });
    }

    /**
     * Proses satu item: replay -> detektor -> create dalam
     * satu transaksi -> konflik tercatat pasca-rollback.
     *
     * @param  array<string, mixed>  $item
     * @return array{client_uuid: ?string, status: string, daily_report_id: ?int, progress_entry_ids: array<string, int>, reason: ?string}
     */
    private function syncItem(array $item, User $actor): array
    {
        $displayUuid = $this->displayUuid($item['client_uuid'] ?? null);
        $clientUuid = $this->normalizeUuid($item['client_uuid'] ?? null);

        if ($clientUuid === null) {
            return $this->makeResult($displayUuid, 'conflict', null, [], 'SYNC_CLIENT_UUID_INVALID');
        }

        $projectHint = $this->resolveProjectHint($item);
        $identityCompanyId = $projectHint !== null
            ? (int) $projectHint->company_id
            : ($actor->company_id !== null ? (int) $actor->company_id : null);
        $found = $identityCompanyId !== null
            ? $this->findReportForIdentity($identityCompanyId, $clientUuid, includeTrashed: true)
            : null;

        if ($found !== null) {
            $replayOrConflict = $this->replayOrConflictForFound($found, $clientUuid, $item, $projectHint, $actor);

            if ($replayOrConflict !== null) {
                return $replayOrConflict;
            }
        }

        $storedKeys = [];

        try {
            $created = DB::transaction(function () use ($item, $actor, $clientUuid, $projectHint, &$storedKeys): array {
                return $this->createItemInTransaction($item, $actor, $clientUuid, $projectHint, $storedKeys);
            });

            return $this->makeResult(
                $clientUuid,
                'created',
                $created['daily_report_id'],
                $created['progress_entry_ids'],
                null,
            );
        } catch (Throwable $e) {
            // Transaksi item sudah rollback di titik ini;
            // cleanup kunci S3 dan baris konflik dilakukan
            // sesudahnya (ruling K13).
            $this->deleteStoredFiles($storedKeys);

            $replayed = $this->replayAfterCreateFailure($e, $identityCompanyId, $clientUuid, $actor);

            if ($replayed !== null) {
                return $replayed;
            }

            $reason = $this->reasonCodeFor($e, $identityCompanyId, $clientUuid);
            $this->recordConflict($actor, $clientUuid, $reason, $item, $projectHint, $found);

            return $this->makeResult($clientUuid, 'conflict', null, [], $reason);
        }
    }

    /**
     * Putusan untuk laporan existing se-identitas komposit:
     * replay, atau konflik (asing/terarsip/luar scope cabang).
     * Null bila tidak ada putusan replay di titik ini (tidak
     * ditemukan — pemanggil melanjutkan ke create).
     *
     * @param  array<string, mixed>  $item
     * @return array{client_uuid: ?string, status: string, daily_report_id: ?int, progress_entry_ids: array<string, int>, reason: ?string}|null
     */
    private function replayOrConflictForFound(
        DailyReport $found,
        string $clientUuid,
        array $item,
        ?Project $projectHint,
        User $actor,
    ): ?array {
        if ($actor->company_id !== null && (int) $actor->company_id !== (int) $found->company_id) {
            $this->recordConflict($actor, $clientUuid, 'SYNC_CLIENT_UUID_FOREIGN', $item, $projectHint, $found);

            return $this->makeResult($clientUuid, 'conflict', null, [], 'SYNC_CLIENT_UUID_FOREIGN');
        }

        if ($found->trashed()) {
            $this->recordConflict($actor, $clientUuid, 'SYNC_CLIENT_UUID_TRASHED', $item, $projectHint, $found);

            return $this->makeResult($clientUuid, 'conflict', null, [], 'SYNC_CLIENT_UUID_TRASHED');
        }

        if (! $this->withinScope($actor, $found)) {
            $this->recordConflict($actor, $clientUuid, 'AUTHORIZATION_FAILED', $item, $projectHint, $found);

            return $this->makeResult($clientUuid, 'conflict', null, [], 'AUTHORIZATION_FAILED');
        }

        return $this->replayResult($found);
    }

    /**
     * Isi transaksi satu item: detektor konflik penuh, lalu
     * create lewat service kanonis. Kunci S3 yang lahir
     * ditampung ke $storedKeys (href) untuk cleanup pasca-
     * rollback oleh pemanggil.
     *
     * @param  array<string, mixed>  $item
     * @param  list<string>  $storedKeys
     * @return array{daily_report_id: int, progress_entry_ids: array<string, int>}
     */
    private function createItemInTransaction(
        array $item,
        User $actor,
        string $clientUuid,
        ?Project $projectHint,
        array &$storedKeys,
    ): array {
        if ($projectHint === null) {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib terisi dan ditemukan.'],
            ]);
        }

        $project = $projectHint;
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $reportDate = $this->parseDate($item['report_date'] ?? null, 'report_date');
        $this->periodLockService->ensureOpen(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $project->id,
            new DateTimeImmutable($reportDate),
        );

        $entries = $this->validatedEntries($item['progress_entries'] ?? [], $project);
        $this->assertIntraPayloadVolumeNotExceeded($entries);

        $report = $this->dailyReportService->create([
            'project_id' => (int) $project->id,
            'report_date' => $reportDate,
            'weather' => $item['weather'] ?? null,
            'work_summary' => $item['work_summary'] ?? null,
            'obstacles' => $item['obstacles'] ?? null,
            'instructions' => $item['instructions'] ?? null,
            'manpower_entries' => $item['manpower_entries'] ?? null,
            'equipment_entries' => $item['equipment_entries'] ?? null,
            'client_uuid' => $clientUuid,
        ], $actor);

        $entryIds = [];

        foreach ($entries as $entry) {
            $createdEntry = $this->progressEntryService->create([
                'daily_report_id' => (int) $report->id,
                'rab_item_id' => (int) $entry['rab_item_id'],
                'progress_date' => $entry['_parsed_progress_date'],
                'period_volume' => $entry['period_volume'] ?? null,
                'measured_by' => $entry['measured_by'] ?? null,
                'notes' => $entry['notes'] ?? null,
                'client_uuid' => $entry['client_uuid'] ?? null,
            ], $actor);

            $entryUuid = $this->normalizeUuid($entry['client_uuid'] ?? null);

            if ($entryUuid !== null) {
                $entryIds[$entryUuid] = (int) $createdEntry->id;
            }

            $this->attachEntryFiles($createdEntry, $entry, $actor, $storedKeys);
        }

        return [
            'daily_report_id' => (int) $report->id,
            'progress_entry_ids' => $entryIds,
        ];
    }

    /**
     * Detektor per entry sebelum create apa pun: tanggal ketat
     * + ensureOpen(progress_date), RabItem ditemukan se-proyek,
     * revisi Approved, gate shop drawing. Validasi volume/
     * client_uuid tetap milik ProgressEntryService saat create.
     *
     * @return list<array<string, mixed>>
     */
    private function validatedEntries(mixed $rawEntries, Project $project): array
    {
        if ($rawEntries === null) {
            $rawEntries = [];
        }

        if (! is_array($rawEntries)) {
            throw ValidationException::withMessages([
                'progress_entries' => ['Baris progres tidak valid.'],
            ]);
        }

        $entries = [];

        foreach (array_values($rawEntries) as $index => $rawEntry) {
            if (! is_array($rawEntry)) {
                throw ValidationException::withMessages([
                    "progress_entries.{$index}" => ['Baris progres tidak valid.'],
                ]);
            }

            $progressDate = $this->parseDate($rawEntry['progress_date'] ?? null, 'progress_date');
            $this->periodLockService->ensureOpen(
                (int) $project->company_id,
                $project->branch_id !== null ? (int) $project->branch_id : null,
                (int) $project->id,
                new DateTimeImmutable($progressDate),
            );

            $rabItem = $this->resolveRabItemForSync($rawEntry['rab_item_id'] ?? null, $project);
            $this->assertWorkAllowedForItem($rabItem);

            $entries[] = array_merge($rawEntry, [
                '_parsed_progress_date' => $progressDate,
                '_rab_item' => $rabItem,
            ]);
        }

        return $entries;
    }

    /**
     * RabItem entry sinkron: ditemukan tanpa trashed dan
     * se-proyek dengan proyek item
     * (PROGRESS_RAB_ITEM_MISMATCH, kode yang sama dengan
     * ProgressEntryService); revisi induk wajib Approved.
     *
     * @throws DomainException PROGRESS_RAB_ITEM_MISMATCH | RAB_REVISION_NOT_APPROVED
     */
    private function resolveRabItemForSync(mixed $value, Project $project): RabItem
    {
        $itemId = $this->positiveId($value);
        $item = $itemId !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($itemId)
            : null;

        if ($item === null || (int) $item->project_id !== (int) $project->id) {
            throw new DomainException('PROGRESS_RAB_ITEM_MISMATCH');
        }

        $revision = RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($item->rab_revision_id);

        if ($revision === null || $revision->status !== RabRevision::STATUS_APPROVED) {
            throw new DomainException('RAB_REVISION_NOT_APPROVED');
        }

        return $item;
    }

    /**
     * @throws DomainException SHOP_DRAWING_NOT_APPROVED
     */
    private function assertWorkAllowedForItem(RabItem $item): void
    {
        $this->shopDrawingService->assertWorkAllowed((int) $item->id);
    }

    /**
     * Ruling K9: agregasikan volume per RabItem dari seluruh
     * entry item ini dan jumlahkan dengan reservasi existing
     * (Draft+Submitted+Approved); total melampaui volume
     * RabItem = konflik sebelum create apa pun. Volume yang
     * tidak dapat di-parse agregasi dilewati — validasi
     * formatnya tetap milik ProgressEntryService saat create
     * (dan akan menjadi konflik field period_volume).
     *
     * @param  list<array<string, mixed>>  $entries
     *
     * @throws DomainException PROGRESS_VOLUME_EXCEEDED
     */
    private function assertIntraPayloadVolumeNotExceeded(array $entries): void
    {
        $sumsByItem = [];
        $itemsById = [];

        foreach ($entries as $entry) {
            $item = $entry['_rab_item'];
            $itemsById[(int) $item->id] = $item;
            $volume = $this->aggregatableVolume($entry['period_volume'] ?? null);

            if ($volume === null) {
                continue;
            }

            $sumsByItem[(int) $item->id] = bcadd($sumsByItem[(int) $item->id] ?? '0.0000', $volume, 4);
        }

        foreach ($sumsByItem as $rabItemId => $candidateSum) {
            $reserved = $this->reservedVolume($rabItemId);
            $volume = bcadd((string) ($itemsById[$rabItemId]->volume ?? '0'), '0', 4);

            if (bccomp(bcadd($reserved, $candidateSum, 4), $volume, 4) > 0) {
                throw new DomainException('PROGRESS_VOLUME_EXCEEDED');
            }
        }
    }

    /**
     * Volume tereservasi existing untuk satu RabItem (status
     * Draft/Submitted/Approved per ruling K3), bcmath skala 4.
     */
    private function reservedVolume(int $rabItemId): string
    {
        $volumes = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', $rabItemId)
            ->whereIn('status', self::RESERVING_STATUSES)
            ->orderBy('id')
            ->pluck('period_volume');

        $total = '0.0000';

        foreach ($volumes as $volume) {
            $total = bcadd($total, (string) $volume, 4);
        }

        return $total;
    }

    /**
     * Parse volume hanya untuk agregasi K9: pola regex yang
     * sama dengan ProgressEntryService (paling banyak 4 digit
     * desimal, > 0); nilai lain null (ditolak service saat
     * create, bukan di sini).
     */
    private function aggregatableVolume(mixed $value): ?string
    {
        if (is_int($value)) {
            $candidate = (string) $value;
        } elseif (is_float($value) && is_finite($value)) {
            $candidate = rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.');
            $candidate = $candidate === '' || $candidate === '-' ? '0' : $candidate;
        } elseif (is_string($value)) {
            $candidate = trim($value);
        } else {
            return null;
        }

        if (preg_match('/^-?(?:\d+(?:\.\d{1,4})?|\.\d{1,4})$/', $candidate) !== 1) {
            return null;
        }

        $normalized = bcadd($candidate, '0', 4);

        return bccomp($normalized, '0', 4) > 0 ? $normalized : null;
    }

    /**
     * Lampirkan berkas terisi satu entry (urutan brief) lewat
     * ProgressEvidenceService dan tampung kunci kanonisnya.
     *
     * @param  array<string, mixed>  $entry
     * @param  list<string>  $storedKeys
     *
     * @throws ValidationException Bila nilai files bukan UploadedFile
     */
    private function attachEntryFiles(ProgressEntry $entry, array $entryData, User $actor, array &$storedKeys): void
    {
        $files = $entryData['files'] ?? [];

        if (! is_array($files)) {
            throw ValidationException::withMessages([
                'files' => ['Berkas bukti progres tidak valid.'],
            ]);
        }

        foreach (self::EVIDENCE_TYPES as $type) {
            $file = $files[$type] ?? null;

            if ($file === null) {
                continue;
            }

            if (! $file instanceof UploadedFile) {
                throw ValidationException::withMessages([
                    "files.{$type}" => ['Berkas bukti progres wajib berupa file unggahan.'],
                ]);
            }

            $attachment = $this->progressEvidenceService->attachEvidence(
                (int) $entry->id,
                $type,
                $file,
                $actor,
            );
            $storedKeys[] = (string) $attachment->file_path;
        }
    }

    /**
     * Race create: unique-violation (atau validasi client_uuid
     * yang kalah race) sesudah baris pemenang commit diperlakukan
     * sebagai replay. Baris terarsip bukan replay — pemanggil
     * melewatinya sebagai konflik lewat reasonCodeFor.
     */
    private function replayAfterCreateFailure(Throwable $e, ?int $identityCompanyId, string $clientUuid, User $actor): ?array
    {
        $isClientUuidRace = $e instanceof QueryException
            || ($e instanceof ValidationException && array_key_exists('client_uuid', $e->errors()));

        if (! $isClientUuidRace || $identityCompanyId === null) {
            return null;
        }

        $existing = $this->findReportForIdentity($identityCompanyId, $clientUuid, includeTrashed: false);

        if ($existing === null || $existing->trashed()) {
            return null;
        }

        if ($actor->company_id !== null && (int) $actor->company_id !== (int) $existing->company_id) {
            return null;
        }

        if (! $this->withinScope($actor, $existing)) {
            return null;
        }

        return $this->replayResult($existing);
    }

    /**
     * reason_code dari exception penyebab: kode DomainException,
     * nama field pertama ValidationException, AUTHORIZATION_
     * FAILED, project_id untuk proyek tak ditemukan, dan kode
     * sinkron untuk kegagalan tak terduga per item.
     */
    private function reasonCodeFor(Throwable $e, ?int $identityCompanyId, string $clientUuid): string
    {
        if ($e instanceof AuthorizationException) {
            return 'AUTHORIZATION_FAILED';
        }

        if ($e instanceof ValidationException) {
            $fields = array_keys($e->errors());

            return $fields[0] ?? 'VALIDATION_FAILED';
        }

        if ($e instanceof DomainException) {
            return $e->getMessage() !== '' ? $e->getMessage() : 'SYNC_ITEM_FAILED';
        }

        if ($e instanceof ModelNotFoundException) {
            return 'project_id';
        }

        if ($e instanceof QueryException) {
            if ($identityCompanyId !== null) {
                $existing = $this->findReportForIdentity($identityCompanyId, $clientUuid, includeTrashed: true);

                if ($existing !== null && $existing->trashed()) {
                    return 'SYNC_CLIENT_UUID_TRASHED';
                }
            }

            return stripos($e->getMessage(), 'client_uuid') !== false
                ? 'SYNC_CLIENT_UUID_CONFLICT'
                : 'SYNC_ITEM_FAILED';
        }

        return 'SYNC_ITEM_FAILED';
    }

    /**
     * Upsert stage-aware baris konflik untuk identitas komposit
     * item ini (fix round 1/5): kunci baris existing
     * `(company_id, client_uuid)` di dalam transaksi pencatatan
     * konflik itu sendiri; bila ada, baris yang sama diperbarui
     * menjadi kegagalan terbaru — status Open, reason_code/
     * payload/actor/project/branch konteks terbaru,
     * resolved_by/resolved_at dikosongkan, dan deleted_at
     * dikosongkan bila baris existing ter-soft-delete (baris
     * konflik ini hidup kembali sebagai antrean aktif yang
     * sama; tidak ada DailyReport yang di-resurrect di jalur
     * ini). Bila belum ada, buat baru. Tidak pernah ada baris
     * kedua untuk identitas yang sama. Unique-violation race
     * (dua kegagalan konkuren) memuat ulang baris pemenang
     * lalu memperbarui baris yang sama.
     *
     * Company konflik: company aktor bila aktor terikat dan
     * proyek item milik company lain (kasus foreign/replay
     * asing — baris tidak boleh masuk antrean pemilik data),
     * selain itu company proyek/laporan yang menjadi konteks
     * item. Null bila company tidak dapat ditentukan (aktor
     * platform tanpa proyek yang dapat di-resolve) — hasil
     * tetap conflict tanpa baris.
     *
     * @param  array<string, mixed>  $item
     */
    private function recordConflict(
        User $actor,
        string $clientUuid,
        string $reasonCode,
        array $item,
        ?Project $projectHint,
        ?DailyReport $found,
    ): ?FieldSyncConflict {
        $companyId = $this->conflictCompanyId($actor, $projectHint, $found);

        if ($companyId === null) {
            return null;
        }

        $branchId = $this->conflictBranchId($companyId, $actor, $projectHint, $found);
        $projectId = $projectHint !== null && (int) $projectHint->company_id === $companyId
            ? (int) $projectHint->id
            : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $summary = $this->payloadSummary($item);

        $applyLatestFailure = static function (FieldSyncConflict $conflict) use ($branchId, $projectId, $actorId, $reasonCode, $summary): FieldSyncConflict {
            $conflict->branch_id = $branchId;
            $conflict->project_id = $projectId;
            $conflict->actor_id = $actorId;
            $conflict->reason_code = $reasonCode;
            $conflict->payload = $summary;
            $conflict->status = FieldSyncConflict::STATUS_OPEN;
            $conflict->resolved_by = null;
            $conflict->resolved_at = null;
            $conflict->deleted_at = null;
            $conflict->save();

            return $conflict;
        };

        $upsert = function () use ($companyId, $clientUuid, $branchId, $projectId, $actorId, $reasonCode, $summary, $applyLatestFailure): FieldSyncConflict {
            return DB::transaction(function () use ($companyId, $clientUuid, $branchId, $projectId, $actorId, $reasonCode, $summary, $applyLatestFailure): FieldSyncConflict {
                /** @var ?FieldSyncConflict $existing */
                $existing = FieldSyncConflict::query()
                    ->withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('client_uuid', $clientUuid)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return $applyLatestFailure($existing);
                }

                return FieldSyncConflict::query()->create([
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'project_id' => $projectId,
                    'actor_id' => $actorId,
                    'client_uuid' => $clientUuid,
                    'reason_code' => $reasonCode,
                    'payload' => $summary,
                    'status' => FieldSyncConflict::STATUS_OPEN,
                    'resolved_by' => null,
                    'resolved_at' => null,
                ]);
            });
        };

        try {
            return $this->companyContext->runWith($companyId, $branchId, $actorId, $upsert);
        } catch (QueryException $e) {
            // Race dua kegagalan konkuren untuk identitas yang
            // sama: baris pemenang sudah commit; kunci dan
            // perbarui baris yang sama dengan kegagalan ini.
            return $this->companyContext->runWith(
                $companyId,
                $branchId,
                $actorId,
                function () use ($companyId, $clientUuid, $applyLatestFailure, $e): FieldSyncConflict {
                    return DB::transaction(function () use ($companyId, $clientUuid, $applyLatestFailure, $e): FieldSyncConflict {
                        /** @var ?FieldSyncConflict $winner */
                        $winner = FieldSyncConflict::query()
                            ->withoutGlobalScopes()
                            ->where('company_id', $companyId)
                            ->where('client_uuid', $clientUuid)
                            ->lockForUpdate()
                            ->first();

                        if ($winner === null) {
                            throw $e;
                        }

                        return $applyLatestFailure($winner);
                    });
                },
            );
        }
    }

    private function conflictCompanyId(User $actor, ?Project $projectHint, ?DailyReport $found): ?int
    {
        if ($actor->company_id !== null
            && $projectHint !== null
            && (int) $actor->company_id !== (int) $projectHint->company_id) {
            return (int) $actor->company_id;
        }

        if ($projectHint !== null) {
            return (int) $projectHint->company_id;
        }

        if ($found !== null) {
            return (int) $found->company_id;
        }

        return $actor->company_id !== null ? (int) $actor->company_id : null;
    }

    private function conflictBranchId(int $companyId, User $actor, ?Project $projectHint, ?DailyReport $found): ?int
    {
        if ($projectHint !== null && (int) $projectHint->company_id === $companyId) {
            return $projectHint->branch_id !== null ? (int) $projectHint->branch_id : null;
        }

        if ($found !== null && (int) $found->company_id === $companyId) {
            return $found->branch_id !== null ? (int) $found->branch_id : null;
        }

        return $actor->branch_id !== null ? (int) $actor->branch_id : null;
    }

    /**
     * Ringkasan payload tanpa isi berkas: seluruh field skalar/
     * larik item, dengan berkas diganti metadata (tipe kunci,
     * nama asli klien untuk tampilan koreksi, ukuran) — isi file
     * dan path temp upload tidak pernah disimpan.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function payloadSummary(array $item): array
    {
        $summary = [];

        foreach ($item as $key => $value) {
            if ($key === 'progress_entries') {
                continue;
            }

            $summary[(string) $key] = $this->sanitizeSummaryValue($value);
        }

        $summary['progress_entries'] = [];

        $rawEntries = $item['progress_entries'] ?? [];

        if (is_array($rawEntries)) {
            foreach (array_values($rawEntries) as $rawEntry) {
                if (! is_array($rawEntry)) {
                    $summary['progress_entries'][] = ['value' => $this->sanitizeSummaryValue($rawEntry)];

                    continue;
                }

                $entrySummary = [];

                foreach ($rawEntry as $key => $value) {
                    if ($key === 'files') {
                        continue;
                    }

                    $entrySummary[(string) $key] = $this->sanitizeSummaryValue($value);
                }

                $entrySummary['files'] = $this->filesSummary($rawEntry['files'] ?? []);
                $summary['progress_entries'][] = $entrySummary;
            }
        }

        return $summary;
    }

    /**
     * @return list<array{type: string, name: ?string, size: ?int}>
     */
    private function filesSummary(mixed $files): array
    {
        if (! is_array($files)) {
            return [];
        }

        $summary = [];

        foreach ($files as $type => $file) {
            if ($file instanceof UploadedFile) {
                $size = $file->getSize();

                $summary[] = [
                    'type' => (string) $type,
                    'name' => $file->getClientOriginalName(),
                    'size' => $size !== false ? (int) $size : null,
                ];
            } elseif ($file !== null) {
                $summary[] = [
                    'type' => (string) $type,
                    'name' => is_string($file) ? $file : null,
                    'size' => null,
                ];
            }
        }

        return $summary;
    }

    private function sanitizeSummaryValue(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            $size = $value->getSize();

            return [
                '_file' => true,
                'name' => $value->getClientOriginalName(),
                'size' => $size !== false ? (int) $size : null,
            ];
        }

        if (is_array($value)) {
            $sanitized = [];

            foreach ($value as $key => $nested) {
                $sanitized[$key] = $this->sanitizeSummaryValue($nested);
            }

            return $sanitized;
        }

        return is_scalar($value) || $value === null ? $value : null;
    }

    /**
     * Hasil replay dari laporan existing: id laporan + peta
     * client_uuid entry existing -> id (entry tanpa UUID atau
     * terarsip tidak dimasukkan).
     *
     * @return array{client_uuid: ?string, status: string, daily_report_id: ?int, progress_entry_ids: array<string, int>, reason: ?string}
     */
    private function replayResult(DailyReport $report): array
    {
        $entryIds = [];

        foreach ($report->progressEntries()->get() as $entry) {
            if ($entry->client_uuid !== null && $entry->client_uuid !== '') {
                $entryIds[(string) $entry->client_uuid] = (int) $entry->id;
            }
        }

        return $this->makeResult(
            (string) $report->client_uuid,
            'replayed',
            (int) $report->id,
            $entryIds,
            null,
        );
    }

    /**
     * @param  array<string, int>  $progressEntryIds
     * @return array{client_uuid: ?string, status: string, daily_report_id: ?int, progress_entry_ids: array<string, int>, reason: ?string}
     */
    private function makeResult(
        ?string $clientUuid,
        string $status,
        ?int $dailyReportId,
        array $progressEntryIds,
        ?string $reason,
    ): array {
        return [
            'client_uuid' => $clientUuid,
            'status' => $status,
            'daily_report_id' => $dailyReportId,
            'progress_entry_ids' => $progressEntryIds,
            'reason' => $reason,
        ];
    }

    /**
     * Proyek konteks item untuk identitas/detektor: ditemukan
     * tanpa global scope dan tanpa trashed; null bila id absen/
     * tidak valid/tidak ditemukan (create akan menolaknya
     * sebagai konflik field project_id).
     *
     * @param  array<string, mixed>  $item
     */
    private function resolveProjectHint(array $item): ?Project
    {
        $projectId = $this->positiveId($item['project_id'] ?? null);

        if ($projectId === null) {
            return null;
        }

        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($projectId);
    }

    /**
     * Lookup replay tanpa global scope (termasuk baris
     * terarsip bila $includeTrashed — pemanggil membedakan
     * trashed dari hasil).
     */
    private function findReportForIdentity(int $companyId, string $clientUuid, bool $includeTrashed): ?DailyReport
    {
        return DailyReport::query()
            ->withoutGlobalScopes()
            ->when(! $includeTrashed, static fn ($query) => $query->whereNull('deleted_at'))
            ->where('company_id', $companyId)
            ->where('client_uuid', $clientUuid)
            ->first();
    }

    /**
     * Hapus kunci kanonis S3 yang lahir di item gagal ini.
     * Best-effort per kunci: kegagalan satu kunci tidak boleh
     * membatalkan cleanup kunci lain maupun hasil konflik.
     *
     * @param  list<string>  $storedKeys
     */
    private function deleteStoredFiles(array $storedKeys): void
    {
        foreach (array_unique($storedKeys) as $key) {
            try {
                Storage::disk('s3')->delete($key);
            } catch (Throwable) {
                // Orphan satu kunci diterima mengikuti
                // jendela P-12; kunci lain tetap dibersihkan.
            }
        }
    }

    private function normalizeUuid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $trimmed) !== 1) {
            return null;
        }

        return strtolower($trimmed);
    }

    private function displayUuid(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Parse ketat Y-m-d pola ScheduleService::parseDate.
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

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch pada sinkronisasi offline.');
        }
    }

    /**
     * Tulis satu baris audit domain yang ter-scope
     * company/branch record dan beraktor $actorId, apa pun
     * CompanyContext pemanggil saat ini (pola transmittal).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(FieldSyncConflict $conflict, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $conflict->company_id,
            $conflict->branch_id !== null ? (int) $conflict->branch_id : null,
            $actorId,
            function () use ($conflict, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    FieldSyncConflict::class,
                    (int) $conflict->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
