<?php

namespace App\Domains\Quality\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Quality\Models\LabTest;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah uji lab dan pencatat hasilnya
 * (Task 2 Tahap 6): Draft -> Recorded. Hasil `Pass`/`Fail` adalah
 * nilai yang DICATAT aktor lab/QC di recordResult() — TANPA ambang
 * otomatis, tanpa perbandingan numerik terhadap `result_value`,
 * tanpa approval chain (bukan gate §5.3), dan tanpa pembacaan flag
 * RabItem di create (sampel untuk item tak berflag sah dibuat;
 * gate Task 4 yang membaca flag `requires_lab_test`).
 *
 * Bukti hasil lab BUKAN entitas/tabel baru: ia adalah
 * DocumentAttachment bertipe `lab_result` yang menempel pada uji
 * lewat jalur attachment kanonis tunggal DocumentAttachmentService
 * (storeFile -> attach -> submit lampiran, pola
 * QualityInspectionService::attachEvidence /
 * MaterialApprovalService::attachCertificate). Ini BERBEDA dari
 * sertifikat material Procurement Tahap 4 (`material_certificate`
 * pada MaterialApproval) — file Procurement tidak disentuh di sini.
 * `external_certificate_number` adalah nomor lab eksternal teks
 * bebas dan tidak pernah menempati kolom nomor sistem (LabTest
 * tidak bernomor sistem di Tahap 6). Seluruh pemeriksaan bisnis
 * (scope strict, proyek tidak Closed, status Draft) selesai SEBELUM
 * file disimpan, dan kegagalan attach() sesudah kunci kanonis lahir
 * membersihkan kunci itu sebelum exception diteruskan.
 *
 * Semantik dikunci Interfaces Task 2: semua method mutasi memuat
 * record proyek/item/entry tanpa global scope (anti-trashed —
 * RabItem/ProgressEntry terarsip tidak untuk uji lab baru), lalu
 * memeriksa aktor withinScope strict terhadap proyek dan proyek
 * tidak Closed sebelum tulis/storeFile apa pun. Proyek record
 * selalu diturunkan dari RabItem.project_id. Status revisi RabItem
 * TIDAK diperiksa. PeriodLockService::ensureOpen hanya pada
 * recordResult (posting hasil, memakai test_date), sebelum
 * transaksi penulis; create/updateDraft/attachResult adalah Draft
 * kasar bebas periode.
 *
 * Satu audit per transisi: create/updateDraft menghasilkan tepat
 * satu audit generik observer; recordResult menekan baris generik
 * itu (suppressNextAuditLog) dan menulis tepat satu audit manual
 * `result_recorded` lewat AuditLogger.
 */
class LabTestService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * @var list<string>
     */
    private const TEST_TYPES = [
        LabTest::TYPE_CONCRETE,
        LabTest::TYPE_SOIL,
        LabTest::TYPE_ASPHALT,
        LabTest::TYPE_AGGREGATE,
    ];

    /**
     * @var list<string>
     */
    private const RESULTS = [
        LabTest::RESULT_PASS,
        LabTest::RESULT_FAIL,
    ];

    public function __construct(
        private readonly DocumentAttachmentService $attachmentService,
        private readonly PeriodLockService $periodLockService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Buat uji lab Draft untuk satu RabItem (ProgressEntry
     * spesifik opsional): proyek diturunkan dari RabItem, sample
     * dicatat apa adanya tanpa membaca flag requires_lab_test
     * (gate Task 4 yang membaca flag).
     *
     * @param  array<string, mixed>  $data  rab_item_id, test_type, sample_date, progress_entry_id?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek RabItem
     * @throws DomainException PROJECT_CLOSED | LAB_TEST_RAB_ITEM_NOT_USABLE | LAB_TEST_PROGRESS_ENTRY_MISMATCH
     * @throws ModelNotFoundException Bila proyek RabItem tidak ada/terarsip
     * @throws ValidationException Bila test_type/sample_date tidak valid
     */
    public function create(array $data, User $actor): LabTest
    {
        $resolved = $this->resolveLabTestData($data, $actor, null);
        $project = $resolved['project'];

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            fn (): LabTest => LabTest::create([
                'company_id' => (int) $project->company_id,
                'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
                'project_id' => (int) $project->id,
                'rab_item_id' => (int) $resolved['item']->id,
                'progress_entry_id' => $resolved['entry'] !== null ? (int) $resolved['entry']->id : null,
                'test_type' => $resolved['test_type'],
                'sample_date' => $resolved['sample_date'],
                'test_date' => null,
                'status' => LabTest::STATUS_DRAFT,
                'result_status' => null,
                'result_value' => null,
                'result_unit' => null,
                'tested_by' => null,
                'tested_at' => null,
                'external_certificate_number' => null,
                'notes' => $resolved['notes'],
            ]),
        );
    }

    /**
     * Ubah uji lab Draft (field sama dengan create; kunci absen
     * mempertahankan nilai tersimpan, null eksplisit pada
     * progress_entry_id mengikuti semantik create).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek (lama atau baru)
     * @throws DomainException PROJECT_CLOSED | LAB_TEST_NOT_DRAFT | LAB_TEST_RAB_ITEM_NOT_USABLE | LAB_TEST_PROGRESS_ENTRY_MISMATCH
     * @throws ModelNotFoundException Bila uji/proyek tidak ada/terarsip
     * @throws ValidationException Bila test_type/sample_date tidak valid
     */
    public function updateDraft(int $labTestId, array $data, User $actor): LabTest
    {
        $labTest = $this->findLabTest($labTestId);
        $this->assertWithinStrictScope($actor, $this->projectOfLabTest($labTest));
        $this->assertLabTestDraft($labTest);

        $resolved = $this->resolveLabTestData($data, $actor, $labTest);
        $project = $resolved['project'];

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($labTestId, $resolved, $project): LabTest {
                return DB::transaction(function () use ($labTestId, $resolved, $project): LabTest {
                    $locked = $this->lockLabTest($labTestId);
                    $this->assertLabTestDraft($locked);

                    $locked->company_id = (int) $project->company_id;
                    $locked->branch_id = $project->branch_id !== null ? (int) $project->branch_id : null;
                    $locked->project_id = (int) $project->id;
                    $locked->rab_item_id = (int) $resolved['item']->id;
                    $locked->progress_entry_id = $resolved['entry'] !== null ? (int) $resolved['entry']->id : null;
                    $locked->test_type = $resolved['test_type'];
                    $locked->sample_date = $resolved['sample_date'];
                    $locked->notes = $resolved['notes'];
                    $locked->save();

                    return $locked;
                });
            },
        );
    }

    /**
     * Lampirkan satu berkas hasil lab bertipe `lab_result`
     * (tipe tunggal, tanpa parameter tipe) ke uji Draft:
     * storeFile kanonis -> attach (nomor register memakai kode
     * proyek) -> submit lampiran, seluruhnya dalam
     * runWith(scope uji, aktor). Mengembalikan lampiran berstatus
     * Submitted. Seluruh pemeriksaan bisnis selesai sebelum
     * storeFile(), sehingga penolakan tidak meninggalkan file
     * maupun membakar nomor register. Sertifikat material
     * (`material_certificate`, attachable MaterialApproval) TIDAK
     * pernah dipakai di sini.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek uji
     * @throws DomainException PROJECT_CLOSED | LAB_TEST_NOT_ATTACHABLE
     * @throws ModelNotFoundException Bila uji/proyek tidak ada/terarsip
     */
    public function attachResult(int $labTestId, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        $labTest = $this->findLabTest($labTestId);
        $project = $this->projectOfLabTest($labTest);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if ($labTest->status !== LabTest::STATUS_DRAFT) {
            throw new DomainException('LAB_TEST_NOT_ATTACHABLE');
        }

        $companyId = (int) $labTest->company_id;
        $branchId = $labTest->branch_id !== null ? (int) $labTest->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedIssuer = $issuer !== null && trim($issuer) !== '' ? trim($issuer) : null;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($labTest, $file, $companyId, $branchId, $actorId, $normalizedIssuer, $project): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, $companyId);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu sebelum exception diteruskan
                // (pola QualityInspectionService). Kegagalan sesudah
                // attach() sukses (submit lampiran) mempertahankan
                // pasangan baris Draft + kunci kanonis yang konsisten.
                try {
                    $attachment = $this->attachmentService->attach(
                        LabTest::class,
                        (int) $labTest->id,
                        'lab_result',
                        $filePath,
                        $actorId,
                        $normalizedIssuer,
                        (string) $project->code,
                        $branchId,
                        (int) $project->id,
                    );
                } catch (\Throwable $e) {
                    Storage::disk('s3')->delete($filePath);

                    throw $e;
                }

                $submitted = $this->attachmentService->submit((int) $attachment->id, $actorId);

                return $submitted->fresh() ?? $submitted;
            },
        );
    }

    /**
     * Catat hasil uji lab Draft: `result_status` wajib Pass|Fail;
     * `test_date` wajib parse ketat Y-m-d dan >= sample_date;
     * `result_value` (bila diisi) wajib string desimal polos yang
     * sesudah trim lolos regex `^\d+(\.\d+)?$` dengan maksimal 4
     * digit desimal (lebih → ditolak, tidak dibulatkan diam-diam)
     * lalu dinormalisasi bcadd skala 4; `result_unit` wajib
     * non-kosong sesudah trim; `tested_by` kosong = aktor, bila
     * diisi wajib user se-company proyek;
     * `external_certificate_number` teks bebas nullable terpisah
     * dari nomor sistem. Status DICATAT aktor — TIDAK ADA
     * perbandingan ambang numerik di mana pun.
     * PeriodLockService::ensureOpen(test_date) berjalan SEBELUM
     * transaksi penulis. Efek: status Recorded, seluruh field hasil
     * + tested_at terisi, tepat satu audit manual `result_recorded`
     * (observer generik ditekan). Sesudah Recorded uji beku.
     *
     * @param  array<string, mixed>  $data  test_date, result_value?, result_unit, result_status, tested_by?, external_certificate_number?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek uji
     * @throws DomainException PROJECT_CLOSED | LAB_TEST_NOT_DRAFT | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila uji/proyek tidak ada/terarsip
     * @throws ValidationException Bila test_date/result_value/result_unit/result_status/tested_by tidak valid
     */
    public function recordResult(int $labTestId, array $data, User $actor): LabTest
    {
        $labTest = $this->findLabTest($labTestId);
        $project = $this->projectOfLabTest($labTest);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertLabTestDraft($labTest);

        $resultStatus = $data['result_status'] ?? null;

        if (! is_string($resultStatus) || ! in_array($resultStatus, self::RESULTS, true)) {
            throw ValidationException::withMessages([
                'result_status' => ['Hasil uji lab wajib salah satu dari: '.implode(', ', self::RESULTS).'.'],
            ]);
        }

        $testDate = $this->parseDate($data['test_date'] ?? null, 'test_date');
        $sampleDate = $labTest->sample_date instanceof DateTimeInterface
            ? $labTest->sample_date->format('Y-m-d')
            : (string) $labTest->sample_date;

        if ($testDate < $sampleDate) {
            throw ValidationException::withMessages([
                'test_date' => ['Tanggal uji tidak boleh sebelum tanggal sampel.'],
            ]);
        }

        $resultValue = $this->normalizeResultValue(
            array_key_exists('result_value', $data) ? $data['result_value'] : null,
        );

        $resultUnit = $this->normalizeRequiredText(
            array_key_exists('result_unit', $data) ? $data['result_unit'] : null,
            'result_unit',
            'Satuan hasil uji wajib diisi.',
        );

        $testedBy = $this->resolveAssignedUserId(
            array_key_exists('tested_by', $data) ? $data['tested_by'] : null,
            $project,
            $actor,
            'tested_by',
            'Teknisi uji lab wajib pengguna se-company dengan proyek.',
        );

        $externalNumber = array_key_exists('external_certificate_number', $data)
            ? $this->normalizeNullableText($data['external_certificate_number'])
            : $labTest->external_certificate_number;

        $notes = array_key_exists('notes', $data)
            ? $this->normalizeNullableText($data['notes'])
            : $labTest->notes;

        $this->periodLockService->ensureOpen(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $project->id,
            new DateTimeImmutable($testDate),
        );

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            $actorId,
            function () use ($labTestId, $resultStatus, $testDate, $resultValue, $resultUnit, $testedBy, $externalNumber, $notes, $actor, $actorId): LabTest {
                return DB::transaction(function () use ($labTestId, $resultStatus, $testDate, $resultValue, $resultUnit, $testedBy, $externalNumber, $notes, $actor, $actorId): LabTest {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockLabTest($labTestId);
                    $lockedProject = $this->projectOfLabTest($locked);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertLabTestDraft($locked);

                    $before = [
                        'status' => (string) $locked->status,
                        'result_status' => $locked->result_status !== null ? (string) $locked->result_status : null,
                    ];

                    $locked->status = LabTest::STATUS_RECORDED;
                    $locked->test_date = $testDate;
                    $locked->result_status = $resultStatus;
                    $locked->result_value = $resultValue;
                    $locked->result_unit = $resultUnit;
                    $locked->tested_by = $testedBy;
                    $locked->tested_at = now();
                    $locked->external_certificate_number = $externalNumber;
                    $locked->notes = $notes;

                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'result_recorded', $before, [
                        'status' => LabTest::STATUS_RECORDED,
                        'test_date' => $testDate,
                        'result_status' => $resultStatus,
                        'result_value' => $resultValue,
                        'result_unit' => $resultUnit,
                        'tested_by' => $testedBy,
                        'tested_at' => $locked->tested_at->format('Y-m-d H:i:s'),
                        'external_certificate_number' => $externalNumber,
                    ], $actorId);

                    return $locked;
                });
            },
        );
    }

    /**
     * Bacaan gate Task 4 — definisi covering Plan Tahap 6 persis
     * (implementasi Task 2; sama dengan definisi
     * QualityInspectionService::gateResultForEntry dari Task 1 yang
     * dikonsumsi Task 4 tanpa penurunan ulang — ruling C-2):
     *
     * - Covering: uji lab tanpa trashed dengan `rab_item_id` sama
     *   dengan entry DAN (`progress_entry_id IS NULL` atau sama
     *   dengan entry itu). Tanpa perbandingan tanggal apa pun.
     * - Precedence fail-closed: bila ada covering ber-`result_status`
     *   `Fail` hasilnya `'Fail'` — satu Fail covering memblokir walau
     *   ada Pass covering lain (bukan last-wins).
     * - Selain itu bila ada covering ber-`result_status` `Pass`
     *   yang memiliki attachment gate-usable bertipe `lab_result`
     *   pada uji itu (usableForGate pola existing: Submitted/
     *   Approved) hasilnya `'Pass'`. Pass tanpa bukti gate-usable
     *   tidak memenuhi.
     * - Selain itu `null` — termasuk uji Draft mana pun
     *   (result_status masih null).
     *
     * Bacaan murni tanpa parameter aktor (pengecualian pola
     * gateAllowsWork): kueri tanpa global scope, anti-trashed.
     * Fail memblokir dengan/tanpa attachment apa pun. Jenis uji
     * (Concrete/Soil/Asphalt/Aggregate) TIDAK dibedakan gate
     * (keterbatasan sadar Global Constraints).
     *
     * @return 'Pass'|'Fail'|null
     */
    public function gateResultForEntry(ProgressEntry $entry): ?string
    {
        $covering = LabTest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', (int) $entry->rab_item_id)
            ->where(static function ($query) use ($entry): void {
                $query->whereNull('progress_entry_id')
                    ->orWhere('progress_entry_id', (int) $entry->id);
            });

        $hasFail = (clone $covering)
            ->where('result_status', LabTest::RESULT_FAIL)
            ->exists();

        if ($hasFail) {
            return LabTest::RESULT_FAIL;
        }

        $passIds = (clone $covering)
            ->where('result_status', LabTest::RESULT_PASS)
            ->pluck('id');

        foreach ($passIds as $passId) {
            if ($this->attachmentService->usableForGate(LabTest::class, (int) $passId, 'lab_result')) {
                return LabTest::RESULT_PASS;
            }
        }

        return null;
    }

    /**
     * Validasi penuh tanpa menulis apa pun (dipakai create dan
     * updateDraft): item efektif -> proyek -> scope strict ->
     * proyek tidak Closed -> entry spesifik -> field skalar.
     * Kunci absen pada update berarti nilai tersimpan. TIDAK
     * membaca flag requires_lab_test.
     *
     * @param  array<string, mixed>  $data
     * @return array{item: RabItem, project: Project, entry: ?ProgressEntry, test_type: string, sample_date: string, notes: ?string}
     */
    private function resolveLabTestData(array $data, User $actor, ?LabTest $existing): array
    {
        $itemId = array_key_exists('rab_item_id', $data)
            ? $data['rab_item_id']
            : $existing?->rab_item_id;

        $item = $this->findRabItemForLabTest($itemId);
        $project = $this->findProject((int) $item->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $entryId = array_key_exists('progress_entry_id', $data)
            ? $data['progress_entry_id']
            : $existing?->progress_entry_id;
        $entry = $this->resolveProgressEntry($entryId, $item, $project);

        $type = array_key_exists('test_type', $data)
            ? $data['test_type']
            : $existing?->test_type;

        if (! is_string($type) || ! in_array($type, self::TEST_TYPES, true)) {
            throw ValidationException::withMessages([
                'test_type' => ['Jenis uji lab wajib salah satu dari: '.implode(', ', self::TEST_TYPES).'.'],
            ]);
        }

        return [
            'item' => $item,
            'project' => $project,
            'entry' => $entry,
            'test_type' => $type,
            'sample_date' => $this->parseDate(
                array_key_exists('sample_date', $data) ? $data['sample_date'] : $existing?->sample_date,
                'sample_date',
            ),
            'notes' => array_key_exists('notes', $data)
                ? $this->normalizeNullableText($data['notes'])
                : $existing?->notes,
        ];
    }

    /**
     * RabItem untuk uji lab baru/berubah: ditemukan tanpa trashed,
     * selain itu LAB_TEST_RAB_ITEM_NOT_USABLE (termasuk id kosong
     * atau tidak valid). Flag requires_lab_test TIDAK diperiksa.
     *
     * @throws DomainException LAB_TEST_RAB_ITEM_NOT_USABLE
     */
    private function findRabItemForLabTest(mixed $value): RabItem
    {
        $itemId = $this->positiveId($value);

        $item = $itemId !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($itemId)
            : null;

        if ($item === null) {
            throw new DomainException('LAB_TEST_RAB_ITEM_NOT_USABLE');
        }

        return $item;
    }

    /**
     * Entry progres spesifik opsional: kosong menjadi null; bila
     * terisi wajib entry tanpa trashed dengan rab_item_id dan
     * project_id yang sama dengan item.
     *
     * @throws DomainException LAB_TEST_PROGRESS_ENTRY_MISMATCH
     */
    private function resolveProgressEntry(mixed $value, RabItem $item, Project $project): ?ProgressEntry
    {
        if ($value === null || $value === '') {
            return null;
        }

        $entryId = $this->positiveId($value);

        $entry = $entryId !== null
            ? ProgressEntry::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($entryId)
            : null;

        if ($entry === null
            || (int) $entry->rab_item_id !== (int) $item->id
            || (int) $entry->project_id !== (int) $project->id) {
            throw new DomainException('LAB_TEST_PROGRESS_ENTRY_MISMATCH');
        }

        return $entry;
    }

    /**
     * User tertugaskan (`tested_by`): kosong berarti aktor; bila
     * terisi wajib menunjuk user se-company dengan proyek (model
     * User tidak memakai SoftDeletes — lookup tanpa global scope
     * BranchScope konteks ambient).
     *
     * @throws ValidationException field yang diberikan
     */
    private function resolveAssignedUserId(mixed $value, Project $project, User $actor, string $field, string $message): int
    {
        if ($value === null || $value === '') {
            return (int) $actor->getAuthIdentifier();
        }

        $userId = $this->positiveId($value);
        $user = $userId !== null
            ? User::query()->withoutGlobalScopes()->find($userId)
            : null;

        if ($user === null || (int) $user->company_id !== (int) $project->company_id) {
            throw ValidationException::withMessages([
                $field => [$message],
            ]);
        }

        return (int) $user->id;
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
     * Angka hasil uji (bila ada): regex desimal polos Global
     * Constraints — tanpa tanda, eksponen, atau pemisah ribuan —
     * maksimal 4 digit desimal, tidak dibulatkan diam-diam, lalu
     * dinormalisasi bcadd skala 4. Kosong/null menjadi null.
     *
     * @throws ValidationException field result_value
     */
    private function normalizeResultValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'result_value' => ['Nilai hasil uji wajib berupa angka desimal.'],
            ]);
        }

        $trimmed = trim($value);

        if (preg_match('/^\d+(\.\d+)?$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'result_value' => ['Nilai hasil uji wajib angka desimal tanpa tanda atau eksponen.'],
            ]);
        }

        $decimalPart = str_contains($trimmed, '.')
            ? substr($trimmed, (int) strpos($trimmed, '.') + 1)
            : '';

        if (strlen($decimalPart) > 4) {
            throw ValidationException::withMessages([
                'result_value' => ['Nilai hasil uji maksimal 4 digit desimal.'],
            ]);
        }

        return bcadd($trimmed, '0', 4);
    }

    /**
     * Teks wajib non-kosong sesudah trim.
     *
     * @throws ValidationException field yang diberikan
     */
    private function normalizeRequiredText(mixed $value, string $field, string $message): string
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => [$message],
        ]);
    }

    /**
     * @throws DomainException LAB_TEST_NOT_DRAFT
     */
    private function assertLabTestDraft(LabTest $labTest): void
    {
        if ($labTest->status !== LabTest::STATUS_DRAFT) {
            throw new DomainException('LAB_TEST_NOT_DRAFT');
        }
    }

    /**
     * Proyek pemilik uji, selalu diturunkan dari
     * RabItem.project_id (lookup item termasuk terarsip hanya
     * untuk membaca project_id itu; proyeknya sendiri wajib ada
     * tanpa trashed).
     */
    private function projectOfLabTest(LabTest $labTest): Project
    {
        $item = RabItem::query()
            ->withoutGlobalScopes()
            ->find($labTest->rab_item_id);

        $projectId = $item !== null ? (int) $item->project_id : (int) $labTest->project_id;

        return $this->findProject($projectId);
    }

    private function findLabTest(int $labTestId): LabTest
    {
        return LabTest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($labTestId);
    }

    /**
     * Ambil satu uji terkunci untuk mutasi. Wajib dipanggil di
     * dalam DB::transaction.
     */
    private function lockLabTest(int $labTestId): LabTest
    {
        /** @var LabTest */
        return LabTest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($labTestId);
    }

    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada uji lab.');
        }
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch
     * uji dengan aktor eksplisit, dalam runWith scope uji (pola
     * QualityInspectionService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(LabTest $labTest, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $labTest->company_id,
            $labTest->branch_id !== null ? (int) $labTest->branch_id : null,
            $actorId,
            function () use ($labTest, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    LabTest::class,
                    (int) $labTest->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }

    /**
     * Id positif dari nilai mixed (int, float integral, atau string
     * numerik polos); selain itu null.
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

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
