<?php

namespace App\Domains\Field\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah pencatatan progres per RabItem
 * (fondasi Task 2): entry Draft di bawah laporan harian Draft.
 * Tidak ada approval/berkas di task ini (Task 3-5), tidak ada
 * konsumsi stok, dan TIDAK ada ensureOpen pada create/updateDraft
 * — Draft kasar bebas periode; titik penegakan period lock ada
 * pada posting berikutnya (submit laporan Task 1, submit
 * kelompok opname Task 4, approval final Task 5).
 *
 * Validasi bersama create/updateDraft (tanpa tulis apa pun
 * sebelum kunci di bawah): laporan induk ada dan Draft
 * (`PROGRESS_REPORT_NOT_DRAFT`), RabItem ditemukan tanpa
 * trashed dan se-proyek dengan laporan
 * (`PROGRESS_RAB_ITEM_MISMATCH`), revisi induk item wajib
 * Approved (`RAB_REVISION_NOT_APPROVED`, kode yang sama dengan
 * ShopDrawingService), `progress_date` parse ketat Y-m-d,
 * `period_volume` regex desimal paling banyak 4 digit desimal
 * dan > 0 (field `period_volume`), `measured_by` bila terisi
 * user se-company proyek (field `measured_by`; kosong = aktor),
 * `client_uuid` format UUID dan belum terpakai entry lain
 * (field `client_uuid`; unique DB global sebagai backstop).
 * Aktor wajib withinScope strict terhadap proyek
 * (`AuthorizationException`) dan proyek wajib tidak Closed
 * (`PROJECT_CLOSED` lewat AssertsProjectNotClosed) serta tidak
 * terarsip. Pemeriksaan scope berjalan sebelum validasi isi
 * (fail-closed terhadap aktor luar scope); guard Closed
 * berjalan sebelum tulis apa pun.
 *
 * Pemeriksaan volume fail-closed (ruling K3: definisi Global
 * menang atas komentar test brief dan baris Interfaces Task 2):
 * volume tereservasi untuk satu RabItem = jumlah
 * `period_volume` entry Draft + Submitted + Approved (Rejected
 * dan terarsip tidak dihitung). Di dalam satu DB::transaction
 * baris RabItem dikunci lockForUpdate lebih dulu, status
 * pasangan (laporan/item/revisi/proyek/entry) diperiksa ulang
 * pada instance terkunci, lalu reservasi + kandidat dibandingkan
 * dengan volume RabItem lewat bccomp skala 4
 * (`PROGRESS_VOLUME_EXCEEDED`) sebelum tulis apa pun. Pada
 * updateDraft entry sendiri dikecualikan dari reservasi, dan
 * urutan kuncinya disamakan ke urutan kanonis final opname:
 * entry -> RabItem lama+baru terurut id -> laporan hasil
 * resolusi (create tetap RabItem -> laporan, subset konsisten
 * karena belum ada entry untuk dikunci).
 * Pemeriksaan ulang dengan definisi yang sama berjalan pada
 * submit kelompok (Task 4) dan approval final (Task 5).
 *
 * Kumulatif & % fisik adalah progres terapprove, BUKAN
 * reservasi: `cumulativeApprovedVolume` hanya menjumlah entry
 * Approved dan `physicalPercent` membaginya dengan volume
 * RabItem (bcdiv skala 6 lalu bcmul '100' skala 4, pola bobot
 * RabRevisionService). Kolom snapshot `cumulative_volume` pada
 * entry selalu null di task ini — diisi Task 5 saat Approved.
 * Kedua kalkulator ini read-only tanpa parameter aktor
 * (pengecualian pola gateAllowsWork; otorisasi baca dilakukan
 * pemanggil lewat policy/resource).
 *
 * Pembuatan/perubahan draft menghasilkan tepat satu audit
 * generik observer per perubahan (tanpa audit manual, tanpa
 * suppress): service berjalan dalam CompanyContext proyek
 * sehingga audit ter-scope company/branch proyek beraktor
 * pembuat. Hari ini tidak ada gate shop drawing/bukti foto di
 * create (Task 3 menambahkannya di attachEvidence, bukan di
 * titik create Task 2).
 */
class ProgressEntryService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * Status yang menahan volume pada pemeriksaan reservasi
     * create/updateDraft (ruling K3).
     *
     * @var list<string>
     */
    private const RESERVING_STATUSES = [
        ProgressEntry::STATUS_DRAFT,
        ProgressEntry::STATUS_SUBMITTED,
        ProgressEntry::STATUS_APPROVED,
    ];

    public function __construct(
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Buat entry progres Draft di bawah laporan Draft.
     *
     * @param  array<string, mixed>  $data  Kunci: daily_report_id, rab_item_id,
     *                                      progress_date, period_volume, measured_by?,
     *                                      notes?, client_uuid? (hanya sinkron Task 6)
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROGRESS_REPORT_NOT_DRAFT | PROGRESS_RAB_ITEM_MISMATCH | RAB_REVISION_NOT_APPROVED | PROGRESS_VOLUME_EXCEEDED | PROJECT_CLOSED
     * @throws ModelNotFoundException Bila proyek laporan tidak ada/terarsip
     * @throws ValidationException Bila progress_date/period_volume/measured_by/client_uuid tidak valid
     */
    public function create(array $data, User $actor): ProgressEntry
    {
        $resolved = $this->resolveEntryData($data, $actor, null);
        $project = $resolved['project'];
        $this->assertProjectNotClosed($project);

        $attributes = [
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'daily_report_id' => (int) $resolved['report']->id,
            'rab_item_id' => (int) $resolved['item']->id,
            // Kelompok opname diisi Task 4; kolom lahir tanpa FK
            // di task ini (ruling K1) dan selalu null di sini.
            'opname_period_id' => null,
            'measured_by' => $resolved['measured_by'],
            'verified_by' => null,
            'progress_date' => $resolved['progress_date'],
            'period_volume' => $resolved['period_volume'],
            // Snapshot kumulatif Approved diisi Task 5.
            'cumulative_volume' => null,
            'notes' => $resolved['notes'],
            'status' => ProgressEntry::STATUS_DRAFT,
            'client_uuid' => $resolved['client_uuid'],
            'submitted_at' => null,
            'approved_at' => null,
        ];

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($attributes, $actor, $resolved): ProgressEntry {
                return DB::transaction(function () use ($attributes, $actor, $resolved): ProgressEntry {
                    // Kunci RabItem lebih dulu (anti race dua
                    // entry konkuren melampaui volume), lalu
                    // laporan, lalu periksa ulang pada instance
                    // terkunci sebelum reservasi & tulis.
                    $lockedItem = $this->lockRabItem((int) $resolved['item']->id);
                    $lockedReport = $this->lockDailyReport((int) $resolved['report']->id);
                    $this->recheckLockedState($actor, $lockedItem, $lockedReport, null);
                    $this->assertVolumeNotExceeded($lockedItem, $resolved['period_volume'], null);

                    return ProgressEntry::create($attributes);
                });
            },
        );
    }

    /**
     * Ubah entry Draft di bawah laporan Draft. Kunci yang absen
     * mempertahankan nilai entry tersimpan; `daily_report_id`/
     * `rab_item_id` boleh berpindah selama seluruh validasi
     * pasangan baru lolos terhadap pasangan itu. `measured_by`
     * kosong berarti aktor; `client_uuid` kosong mempertahankan
     * nilai tersimpan (form UI tidak pernah mengirimnya).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek (lama atau baru)
     * @throws DomainException PROGRESS_ENTRY_NOT_DRAFT | PROGRESS_REPORT_NOT_DRAFT | PROGRESS_RAB_ITEM_MISMATCH | RAB_REVISION_NOT_APPROVED | PROGRESS_VOLUME_EXCEEDED | PROJECT_CLOSED
     * @throws ModelNotFoundException Bila entry/proyek tidak ada/terarsip
     * @throws ValidationException Bila progress_date/period_volume/measured_by/client_uuid tidak valid
     */
    public function updateDraft(int $progressEntryId, array $data, User $actor): ProgressEntry
    {
        $entry = $this->findProgressEntry($progressEntryId);
        $this->assertWithinStrictScope($actor, $this->findProject((int) $entry->project_id));
        $this->assertEntryDraft($entry);

        $resolved = $this->resolveEntryData($data, $actor, $entry);
        $project = $resolved['project'];
        $this->assertProjectNotClosed($project);

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($progressEntryId, $actor, $resolved, $project): ProgressEntry {
                return DB::transaction(function () use ($progressEntryId, $actor, $resolved, $project): ProgressEntry {
                    // Urutan kunci kanonis final opname (bukan lagi
                    // urutan create RabItem -> entry -> laporan):
                    // entry -> seluruh RabItem berbeda yang disentuh
                    // entry tersimpan lama dan item hasil resolusi
                    // baru, terurut id naik -> laporan hasil resolusi.
                    // Relatif entry < RabItem sama dengan finalisasi
                    // opname (kelompok -> entry -> RabItem -> laporan);
                    // create tetap item -> laporan sebagai subset yang
                    // konsisten karena belum ada entry untuk dikunci.
                    $lockedEntry = $this->lockProgressEntry($progressEntryId);

                    $itemIdsToLock = [
                        (int) $lockedEntry->rab_item_id,
                        (int) $resolved['item']->id,
                    ];
                    $itemIdsToLock = array_values(array_unique($itemIdsToLock));
                    sort($itemIdsToLock, SORT_NUMERIC);

                    $lockedItems = [];

                    foreach ($itemIdsToLock as $itemIdToLock) {
                        $lockedItems[$itemIdToLock] = $this->lockRabItem($itemIdToLock);
                    }

                    $lockedItem = $lockedItems[(int) $resolved['item']->id];
                    $lockedReport = $this->lockDailyReport((int) $resolved['report']->id);
                    $this->recheckLockedState($actor, $lockedItem, $lockedReport, $lockedEntry);
                    $this->assertVolumeNotExceeded($lockedItem, $resolved['period_volume'], (int) $lockedEntry->id);

                    $lockedEntry->company_id = (int) $project->company_id;
                    $lockedEntry->branch_id = $project->branch_id !== null ? (int) $project->branch_id : null;
                    $lockedEntry->project_id = (int) $project->id;
                    $lockedEntry->daily_report_id = (int) $resolved['report']->id;
                    $lockedEntry->rab_item_id = (int) $resolved['item']->id;
                    $lockedEntry->measured_by = $resolved['measured_by'];
                    $lockedEntry->progress_date = $resolved['progress_date'];
                    $lockedEntry->period_volume = $resolved['period_volume'];
                    $lockedEntry->notes = $resolved['notes'];
                    $lockedEntry->client_uuid = $resolved['client_uuid'];
                    $lockedEntry->save();

                    return $lockedEntry;
                });
            },
        );
    }

    /**
     * Jumlah volume entry Approved untuk satu RabItem, bcmath
     * skala 4. '0.0000' bila belum ada (termasuk item tidak
     * ditemukan). Kalkulator read-only tanpa aktor (otorisasi
     * baca dilakukan pemanggil lewat policy/resource).
     */
    public function cumulativeApprovedVolume(int $rabItemId): string
    {
        $volumes = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', $rabItemId)
            ->where('status', ProgressEntry::STATUS_APPROVED)
            ->pluck('period_volume');

        $total = '0.0000';

        foreach ($volumes as $volume) {
            $total = bcadd($total, (string) $volume, 4);
        }

        return bcadd($total, '0', 4);
    }

    /**
     * Persentase fisik: kumulatif Approved / volume RabItem x
     * 100 dengan pola RabRevisionService (`bcmul(bcdiv(cum,
     * volume, 6), '100', 4)`). Volume item <= 0 atau item tidak
     * ditemukan -> '0.0000' (backstop anti-bagi-nol; revisi
     * Approved existing selalu bervolume > 0 per validasi
     * Tahap 2).
     */
    public function physicalPercent(int $rabItemId): string
    {
        $item = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($rabItemId);

        if ($item === null) {
            return '0.0000';
        }

        $volume = bcadd((string) ($item->volume ?? '0'), '0', 4);

        if (bccomp($volume, '0', 4) <= 0) {
            return '0.0000';
        }

        $cumulative = $this->cumulativeApprovedVolume($rabItemId);

        return bcmul(bcdiv($cumulative, $volume, 6), '100', 4);
    }

    /**
     * Validasi penuh tanpa menulis apa pun (dipakai create dan
     * updateDraft): pasangan laporan/item yang efektif (kunci
     * absen pada update berarti nilai tersimpan), lalu field
     * skalar. Mengembalikan pasangan + field ternormalisasi.
     *
     * @param  array<string, mixed>  $data
     * @return array{report: DailyReport, item: RabItem, project: Project, progress_date: string, period_volume: string, measured_by: int, notes: ?string, client_uuid: ?string}
     */
    private function resolveEntryData(array $data, User $actor, ?ProgressEntry $existing): array
    {
        $reportId = array_key_exists('daily_report_id', $data)
            ? $data['daily_report_id']
            : $existing?->daily_report_id;
        $itemId = array_key_exists('rab_item_id', $data)
            ? $data['rab_item_id']
            : $existing?->rab_item_id;

        [$report, $item, $project] = $this->resolvePair($reportId, $itemId, $actor);

        $excludeEntryId = $existing !== null ? (int) $existing->id : null;

        return [
            'report' => $report,
            'item' => $item,
            'project' => $project,
            'progress_date' => $this->parseDate(
                array_key_exists('progress_date', $data) ? $data['progress_date'] : $existing?->progress_date,
                'progress_date',
            ),
            'period_volume' => $this->requirePeriodVolume(
                array_key_exists('period_volume', $data) ? $data['period_volume'] : $existing?->period_volume,
            ),
            'measured_by' => $this->resolveMeasuredBy($data, $existing, $project, $actor),
            'notes' => array_key_exists('notes', $data)
                ? $this->normalizeNullableText($data['notes'])
                : $existing?->notes,
            'client_uuid' => $this->resolveClientUuid($data, $existing, $excludeEntryId),
        ];
    }

    /**
     * Pasangan laporan/item efektif: laporan ada dan Draft,
     * aktor withinScope strict terhadap proyek laporan, item
     * tanpa trashed dan se-proyek dengan laporan, revisi induk
     * item Approved. Tanpa global scope konteks ambient.
     *
     * @return array{DailyReport, RabItem, Project}
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek laporan
     * @throws DomainException PROGRESS_REPORT_NOT_DRAFT | PROGRESS_RAB_ITEM_MISMATCH | RAB_REVISION_NOT_APPROVED
     * @throws ModelNotFoundException Bila proyek laporan tidak ada/terarsip
     */
    private function resolvePair(mixed $reportId, mixed $itemId, User $actor): array
    {
        $report = $this->findDailyReportForEntry($reportId);
        $project = $this->findProject((int) $report->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertReportDraft($report);

        $item = $this->findRabItemForEntry($itemId);

        if ((int) $item->project_id !== (int) $report->project_id) {
            throw new DomainException('PROGRESS_RAB_ITEM_MISMATCH');
        }

        $this->assertRevisionApprovedForItem($item);

        return [$report, $item, $project];
    }

    /**
     * Laporan induk untuk entry baru: ditemukan tanpa trashed,
     * selain itu `PROGRESS_REPORT_NOT_DRAFT` (termasuk id
     * kosong/tidak valid/tidak ditemukan).
     *
     * @throws DomainException PROGRESS_REPORT_NOT_DRAFT
     */
    private function findDailyReportForEntry(mixed $value): DailyReport
    {
        $report = $this->positiveId($value) !== null
            ? DailyReport::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find((int) $value)
            : null;

        if ($report === null) {
            throw new DomainException('PROGRESS_REPORT_NOT_DRAFT');
        }

        return $report;
    }

    /**
     * RabItem untuk entry baru: ditemukan tanpa trashed, selain
     * itu `PROGRESS_RAB_ITEM_MISMATCH` (termasuk id tidak valid).
     *
     * @throws DomainException PROGRESS_RAB_ITEM_MISMATCH
     */
    private function findRabItemForEntry(mixed $value): RabItem
    {
        $item = $this->positiveId($value) !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find((int) $value)
            : null;

        if ($item === null) {
            throw new DomainException('PROGRESS_RAB_ITEM_MISMATCH');
        }

        return $item;
    }

    /**
     * Revisi induk item wajib Approved; revisi Draft/Submitted/
     * Rejected/Superseded/hilang-terarsip ditolak dengan kode
     * yang sama.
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
     * Pemeriksaan ulang otoritatif pada instance terkunci di
     * dalam transaksi: scope strict aktor terhadap proyek
     * laporan terkunci, proyek tidak Closed, entry (bila ada)
     * tetap Draft, laporan tetap Draft, item masih se-proyek
     * dengan laporan, revisi induk masih Approved.
     *
     * @throws AuthorizationException|DomainException
     * @throws ModelNotFoundException Bila proyek laporan tidak ada/terarsip
     */
    private function recheckLockedState(User $actor, RabItem $lockedItem, DailyReport $lockedReport, ?ProgressEntry $lockedEntry): Project
    {
        $project = $this->findProject((int) $lockedReport->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if ($lockedEntry !== null) {
            $this->assertEntryDraft($lockedEntry);
        }

        $this->assertReportDraft($lockedReport);

        if ((int) $lockedItem->project_id !== (int) $lockedReport->project_id) {
            throw new DomainException('PROGRESS_RAB_ITEM_MISMATCH');
        }

        $this->assertRevisionApprovedForItem($lockedItem);

        return $project;
    }

    /**
     * Fail-closed reservasi K3: reservasi (Draft + Submitted +
     * Approved, tanpa trashed, entry sendiri dikecualikan pada
     * update) + kandidat tidak boleh melampaui volume RabItem
     * terkunci (bccomp skala 4). Wajib dipanggil sesudah baris
     * RabItem terkunci di dalam transaksi yang sama.
     *
     * @throws DomainException PROGRESS_VOLUME_EXCEEDED
     */
    private function assertVolumeNotExceeded(RabItem $lockedItem, string $candidateVolume, ?int $excludeEntryId): void
    {
        $reserved = $this->reservedVolume((int) $lockedItem->id, $excludeEntryId);
        $volume = bcadd((string) ($lockedItem->volume ?? '0'), '0', 4);

        if (bccomp(bcadd($reserved, $candidateVolume, 4), $volume, 4) > 0) {
            throw new DomainException('PROGRESS_VOLUME_EXCEEDED');
        }
    }

    /**
     * Jumlah volume tereservasi untuk satu RabItem (status
     * Draft/Submitted/Approved per ruling K3), bcmath skala 4.
     */
    private function reservedVolume(int $rabItemId, ?int $excludeEntryId): string
    {
        $volumes = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', $rabItemId)
            ->whereIn('status', self::RESERVING_STATUSES)
            ->when($excludeEntryId !== null, static fn ($query) => $query->whereKeyNot($excludeEntryId))
            ->pluck('period_volume');

        $total = '0.0000';

        foreach ($volumes as $volume) {
            $total = bcadd($total, (string) $volume, 4);
        }

        return $total;
    }

    /**
     * period_volume wajib desimal <= 4 digit desimal dan > 0,
     * dinormalisasi bcmath skala 4. String eksponen ('1e3') dan
     * nilai > 4 digit desimal ('1.23456') ditolak regex sebelum
     * bcmath — tidak pernah dibulatkan diam-diam.
     *
     * @throws ValidationException field period_volume
     */
    private function requirePeriodVolume(mixed $value): string
    {
        $invalid = static fn (): ValidationException => ValidationException::withMessages([
            'period_volume' => ['Volume periode wajib lebih besar dari 0 dengan paling banyak 4 digit desimal.'],
        ]);

        if ($value === null || $value === '' || is_bool($value)) {
            throw $invalid();
        }

        if (is_int($value)) {
            $candidate = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value)) {
                throw $invalid();
            }

            // Format ke 10 digit desimal lalu trim nol ekor
            // SEBELUM regex ≤4 digit yang sama: float dengan
            // lebih dari 4 digit desimal (1.23456, 0.00005)
            // ditolak regex, tidak dibulatkan diam-diam ke
            // skala 4 oleh number_format.
            $candidate = rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.');

            if ($candidate === '' || $candidate === '-') {
                $candidate = '0';
            }
        } elseif (is_string($value)) {
            $candidate = trim($value);
        } else {
            throw $invalid();
        }

        if (preg_match('/^-?(?:\d+(?:\.\d{1,4})?|\.\d{1,4})$/', $candidate) !== 1) {
            throw $invalid();
        }

        $normalized = bcadd($candidate, '0', 4);

        if (bccomp($normalized, '0', 4) <= 0) {
            throw $invalid();
        }

        return $normalized;
    }

    /**
     * Pengukur progres: kunci absen pada update mempertahankan
     * nilai tersimpan; kosong = aktor; bila terisi wajib
     * menunjuk user se-company dengan proyek (model User tidak
     * memakai SoftDeletes — tidak ada konsep terarsip di tabel
     * users; lookup tetap tanpa global scope BranchScope
     * konteks ambient).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException field measured_by
     */
    private function resolveMeasuredBy(array $data, ?ProgressEntry $existing, Project $project, User $actor): int
    {
        // Kunci absen pada update berarti nilai tersimpan —
        // tetap divalidasi ulang terhadap company proyek
        // efektif (entry dapat berpindah laporan/proyek).
        $value = ! array_key_exists('measured_by', $data) && $existing !== null
            ? $existing->measured_by
            : ($data['measured_by'] ?? null);

        if ($value === null || $value === '') {
            return (int) $actor->getAuthIdentifier();
        }

        $userId = $this->positiveId($value);
        $user = $userId !== null
            ? User::query()->withoutGlobalScopes()->find($userId)
            : null;

        if ($user === null || (int) $user->company_id !== (int) $project->company_id) {
            throw ValidationException::withMessages([
                'measured_by' => ['Pengukur progres wajib pengguna se-company dengan proyek.'],
            ]);
        }

        return (int) $user->id;
    }

    /**
     * client_uuid sinkron: kunci absen/kosong mempertahankan
     * nilai tersimpan (null pada create); bila terisi wajib
     * berformat UUID kanonis dan belum dipakai entry lain
     * (pemeriksaan global termasuk baris terarsip — fail-closed;
     * unique DB global menjadi backstop).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException field client_uuid
     */
    private function resolveClientUuid(array $data, ?ProgressEntry $existing, ?int $excludeEntryId): ?string
    {
        if (! array_key_exists('client_uuid', $data)
            || $data['client_uuid'] === null || $data['client_uuid'] === '') {
            return $existing?->client_uuid;
        }

        $value = $data['client_uuid'];

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'client_uuid' => ['client_uuid harus berformat UUID.'],
            ]);
        }

        $trimmed = trim($value);

        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'client_uuid' => ['client_uuid harus berformat UUID.'],
            ]);
        }

        $normalized = strtolower($trimmed);

        $used = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->where('client_uuid', $normalized)
            ->when($excludeEntryId !== null, static fn ($query) => $query->whereKeyNot($excludeEntryId))
            ->exists();

        if ($used) {
            throw ValidationException::withMessages([
                'client_uuid' => ['client_uuid sudah dipakai entry lain.'],
            ]);
        }

        return $normalized;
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
     * @throws DomainException PROGRESS_REPORT_NOT_DRAFT
     */
    private function assertReportDraft(DailyReport $report): void
    {
        if ($report->status !== DailyReport::STATUS_DRAFT) {
            throw new DomainException('PROGRESS_REPORT_NOT_DRAFT');
        }
    }

    /**
     * @throws DomainException PROGRESS_ENTRY_NOT_DRAFT
     */
    private function assertEntryDraft(ProgressEntry $entry): void
    {
        if ($entry->status !== ProgressEntry::STATUS_DRAFT) {
            throw new DomainException('PROGRESS_ENTRY_NOT_DRAFT');
        }
    }

    private function findProgressEntry(int $progressEntryId): ProgressEntry
    {
        return ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($progressEntryId);
    }

    /**
     * Ambil satu entry terkunci untuk updateDraft. Wajib
     * dipanggil di dalam DB::transaction.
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
     * Ambil satu RabItem terkunci. Wajib dipanggil di dalam
     * DB::transaction, sebelum reservasi & tulis (pola
     * StockService::issue).
     */
    private function lockRabItem(int $rabItemId): RabItem
    {
        /** @var RabItem */
        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($rabItemId);
    }

    /**
     * Ambil satu laporan terkunci. Wajib dipanggil di dalam
     * DB::transaction.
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

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada pencatatan progres.');
        }
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
