<?php

namespace App\Domains\Field\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Services\LabTestService;
use App\Domains\Quality\Services\NonConformanceService;
use App\Domains\Quality\Services\QualityInspectionService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Gerbang bukti progres §7.2: lampiran backup kuantitas dan foto
 * pada ProgressEntry (Task 3), pemeriksaan kelengkapan gate, dan
 * penandaan foto wajib Approved saat approval opname final
 * (Task 5). Tipe bukti memakai taksonomi DocumentAttachment
 * existing (`backup_quantity`, `photo_before`, `photo_during`,
 * `photo_after`) — task ini tidak menambah TYPES dan tidak
 * membuat jalur berkas baru.
 *
 * attachEvidence mengikuti pola ShopDrawingService::submitForApproval
 * minus tahap ApprovalService (bukti progres bukan subjek approval
 * attachment tersendiri): seluruh pemeriksaan bisnis selesai
 * SEBELUM file disimpan, lalu dalam CompanyContext::runWith(scope
 * entry, aktor) file ditulis lewat
 * DocumentAttachmentService::storeFile() sebagai satu-satunya
 * pembuat kunci kanonis, baris dibuat lewat ::attach() (cleanup
 * kunci kanonis bila attach() gagal), lalu lampiran diajukan
 * lewat ::submit() pemiliknya. Kegagalan sesudah attach() sukses
 * (mis. submit ditolak) mempertahankan pasangan baris Draft +
 * kunci kanonis yang konsisten, persis perilaku
 * ShopDrawingService — page pemanggil hanya membersihkan temp
 * upload Filament miliknya sendiri.
 *
 * Precondition attachEvidence (brief Task 3 + ruling preflight
 * K8): entry dimuat tanpa global scope konteks ambient dan
 * tanpa trashed; aktor withinScope strict terhadap proyek entry
 * (AuthorizationException — formula strict mutasi, bukan lenient
 * baca attachment); proyek tidak Closed (PROJECT_CLOSED lewat
 * AssertsProjectNotClosed); entry wajib Draft DAN laporan induk
 * Draft|Submitted (bukan Locked) — di luar itu
 * DomainException('PROGRESS_EVIDENCE_NOT_ATTACHABLE'); tipe
 * wajib salah satu dari keempat tipe bukti
 * (ValidationException field `type` memuat daftar pilihan).
 * Scope/Closed/attachable/tipe semuanya diperiksa sebelum
 * storeFile(), sehingga penolakan tidak pernah meninggalkan
 * file di disk maupun membakar nomor register.
 *
 * Satu audit per transisi mengikuti service existing tanpa
 * audit manual tambahan di sini: `created` generik observer saat
 * attach(), `submitted` manual dari ::submit(), dan `approved`
 * manual dari ::markApproved() — masing-masing menekan baris
 * generik pada transisinya sendiri di service pemilik.
 *
 * Gate kelengkapan (assertGateSatisfied) dikunci §7.2: backup
 * kuantitas wajib terikat entry; foto during + after wajib pada
 * setiap ProgressEntry; foto before wajib hanya pada entry
 * pertama per RabItem (requiresBeforePhoto). Status yang
 * memenuhi gate adalah Submitted|Approved
 * (DocumentAttachmentService::usableForGate); Draft/Rejected/
 * Superseded tidak pernah cukup. Sesudah bukti foto/backup,
 * method ini menegakkan gate mutu Tahap 6 (QC, lab, NCR —
 * lihat paragraf berikut). Gate shop drawing bukan bagian
 * method ini maupun attachEvidence: ia tetap langkah pemanggil
 * terpisah pada submit kelompok (Task 4) dan approval final
 * (Task 5 Tahap 5), yang memanggil
 * ShopDrawingService::assertWorkAllowed() existing sendiri
 * persis sesudah assertGateSatisfied.
 *
 * Gate mutu Tahap 6 di dalam assertGateSatisfied, sesudah
 * pemeriksaan foto/backup: bila RabItem entry berflag
 * `requires_qc_inspection`, hasil QualityInspectionService::
 * gateResultForEntry menentukan (`Rejected` ->
 * QUALITY_INSPECTION_REJECTED, null -> QUALITY_INSPECTION_
 * REQUIRED); bila berflag `requires_lab_test`, hasil
 * LabTestService::gateResultForEntry menentukan (`Fail` ->
 * LAB_TEST_FAILED, null -> LAB_TEST_REQUIRED); lalu NCR Open
 * (NonConformanceService::hasOpenForEntry) memblokir TANPA
 * syarat flag. Method ini hanya MENGONSUMSI hasil ketiga
 * service pemilik apa adanya — definisi covering, precedence
 * (Rejected/Fail memblokir walau ada Accepted/Pass),
 * Conditional yang tidak memenuhi, dan kewajiban bukti gate
 * terenkode di masing-masing service pemilik, tidak diturunkan
 * ulang di sini. Bila RabItem tidak ditemukan pemeriksaan flag
 * dilewati tetapi pemeriksaan NCR tetap berjalan (jalur
 * kanonis submit/final sudah mengunci item dan memeriksa
 * revisi Approved lebih dulu).
 *
 * requiresBeforePhoto() dan assertGateSatisfied() adalah bacaan
 * murni tanpa parameter aktor (pengecualian pola gate
 * ShopDrawingService::gateAllowsWork): otorisasi baca/aksi ada
 * di pemanggil (submit/approve Task 4-5 memeriksa aktor strict
 * lebih dulu). Keduanya tidak menulis apa pun.
 */
class ProgressEvidenceService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * Keempat tipe bukti progres yang boleh dilampirkan ke
     * ProgressEntry (subset DocumentAttachment::TYPES existing).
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
     * Foto yang wajib Approved pada setiap entry saat approval
     * final; photo_before ditambah kondisional hanya bila
     * requiresBeforePhoto().
     *
     * @var list<string>
     */
    private const ALWAYS_REQUIRED_PHOTO_TYPES = [
        'photo_during',
        'photo_after',
    ];

    public function __construct(
        private readonly DocumentAttachmentService $attachmentService,
        private readonly CompanyContext $companyContext,
        private readonly QualityInspectionService $qualityInspectionService,
        private readonly LabTestService $labTestService,
        private readonly NonConformanceService $nonConformanceService,
    ) {}

    /**
     * Lampirkan satu berkas bukti Submitted ke entry Draft.
     * Urutan: pemeriksaan bisnis penuh -> runWith(scope entry,
     * aktor) -> storeFile -> attach (+cleanup kunci kanonis bila
     * attach gagal) -> submit lampiran.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek entry
     * @throws DomainException PROJECT_CLOSED | PROGRESS_EVIDENCE_NOT_ATTACHABLE
     * @throws ModelNotFoundException Bila entry/proyek tidak ada/terarsip
     * @throws ValidationException Bila $type bukan tipe bukti progres (field type)
     */
    public function attachEvidence(int $progressEntryId, string $type, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        $entry = $this->findProgressEntry($progressEntryId);
        $project = $this->findProject((int) $entry->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertEntryAttachable($entry);
        $this->assertEvidenceType($type);

        $companyId = (int) $entry->company_id;
        $branchId = $entry->branch_id !== null ? (int) $entry->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedIssuer = $issuer !== null && trim($issuer) !== '' ? trim($issuer) : null;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($entry, $file, $type, $companyId, $branchId, $actorId, $normalizedIssuer, $project): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, $companyId);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu sebelum exception diteruskan
                // (pola ShopDrawingService). Kegagalan sesudah attach()
                // sukses (submit lampiran) mempertahankan pasangan
                // baris Submitted-calon + kunci kanonis yang konsisten.
                try {
                    $attachment = $this->attachmentService->attach(
                        ProgressEntry::class,
                        (int) $entry->id,
                        $type,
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
     * Definisi "entry pertama" plan persis: true bila tidak ada
     * predecessor — entry lain RabItem sama, `(created_at, id)`
     * lebih awal, tanpa trashed, berstatus Submitted/Approved
     * ATAU Draft dengan opname_period_id sama dan tidak null
     * dengan entry ini. Predecessor Draft dari kelompok lain
     * (atau tanpa kelompok) tidak dihitung; penolakan kelompok
     * yang melepas entry pertamanya dengan demikian memindahkan
     * kewajiban before ke entry berikutnya (dinamis, tanpa kolom
     * snapshot).
     */
    public function requiresBeforePhoto(ProgressEntry $entry): bool
    {
        if ($entry->created_at === null) {
            return true;
        }

        $hasPredecessor = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', (int) $entry->rab_item_id)
            ->whereKeyNot((int) $entry->id)
            ->where(static function (Builder $query) use ($entry): void {
                $query->where('created_at', '<', $entry->created_at)
                    ->orWhere(static function (Builder $query) use ($entry): void {
                        $query->where('created_at', $entry->created_at)
                            ->where('id', '<', (int) $entry->id);
                    });
            })
            ->where(static function (Builder $query) use ($entry): void {
                $query->whereIn('status', [
                    ProgressEntry::STATUS_SUBMITTED,
                    ProgressEntry::STATUS_APPROVED,
                ]);

                if ($entry->opname_period_id !== null) {
                    $query->orWhere(static function (Builder $query) use ($entry): void {
                        $query->where('status', ProgressEntry::STATUS_DRAFT)
                            ->where('opname_period_id', (int) $entry->opname_period_id);
                    });
                }
            })
            ->exists();

        return ! $hasPredecessor;
    }

    /**
     * Pemeriksaan gate baca §7.2 dengan urutan exception tetap:
     * PROGRESS_BACKUP_REQUIRED ->
     * PROGRESS_PHOTO_DURING_REQUIRED ->
     * PROGRESS_PHOTO_AFTER_REQUIRED ->
     * PROGRESS_PHOTO_BEFORE_REQUIRED (hanya bila
     * requiresBeforePhoto), lalu gate mutu Tahap 6 sesudahnya:
     * QC (QUALITY_INSPECTION_REJECTED |
     * QUALITY_INSPECTION_REQUIRED, hanya bila RabItem berflag
     * requires_qc_inspection) -> lab (LAB_TEST_FAILED |
     * LAB_TEST_REQUIRED, hanya bila berflag requires_lab_test)
     * -> NCR Open (NONCONFORMANCE_OPEN, tanpa syarat flag).
     * Definisi covering/precedence/bukti dikonsumsi apa adanya
     * dari service pemilik (gateResultForEntry/hasOpenForEntry).
     * Gate shop drawing TIDAK diperiksa di sini — pemanggil
     * (submit Task 4 / approval Task 5)
     * memanggil ShopDrawingService::assertWorkAllowed()
     * sendiri sesudah method ini.
     *
     * @throws DomainException Kode gate di atas bila bukti/hasil mutu tidak terpenuhi
     */
    public function assertGateSatisfied(ProgressEntry $entry): void
    {
        if (! $this->attachmentService->usableForGate(ProgressEntry::class, (int) $entry->id, 'backup_quantity')) {
            throw new DomainException('PROGRESS_BACKUP_REQUIRED');
        }

        if (! $this->attachmentService->usableForGate(ProgressEntry::class, (int) $entry->id, 'photo_during')) {
            throw new DomainException('PROGRESS_PHOTO_DURING_REQUIRED');
        }

        if (! $this->attachmentService->usableForGate(ProgressEntry::class, (int) $entry->id, 'photo_after')) {
            throw new DomainException('PROGRESS_PHOTO_AFTER_REQUIRED');
        }

        if ($this->requiresBeforePhoto($entry)
            && ! $this->attachmentService->usableForGate(ProgressEntry::class, (int) $entry->id, 'photo_before')) {
            throw new DomainException('PROGRESS_PHOTO_BEFORE_REQUIRED');
        }

        // Gate mutu Tahap 6 sesudah foto/backup, urutan QC ->
        // Lab -> NCR persis Interfaces Task 4. RabItem dimuat
        // tanpa global scope/trashed; bila tidak ditemukan
        // pemeriksaan flag dilewati tetapi NCR tetap diperiksa.
        $rabItem = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($entry->rab_item_id);

        if ($rabItem !== null && $rabItem->requires_qc_inspection) {
            $qcResult = $this->qualityInspectionService->gateResultForEntry($entry);

            if ($qcResult === QualityInspection::RESULT_REJECTED) {
                throw new DomainException('QUALITY_INSPECTION_REJECTED');
            }

            if ($qcResult === null) {
                throw new DomainException('QUALITY_INSPECTION_REQUIRED');
            }
        }

        if ($rabItem !== null && $rabItem->requires_lab_test) {
            $labResult = $this->labTestService->gateResultForEntry($entry);

            if ($labResult === LabTest::RESULT_FAIL) {
                throw new DomainException('LAB_TEST_FAILED');
            }

            if ($labResult === null) {
                throw new DomainException('LAB_TEST_REQUIRED');
            }
        }

        if ($this->nonConformanceService->hasOpenForEntry($entry)) {
            throw new DomainException('NONCONFORMANCE_OPEN');
        }
    }

    /**
     * Tandai foto yang disyaratkan menjadi Approved untuk
     * handler Task 5: photo_during/photo_after selalu,
     * photo_before hanya bila requiresBeforePhoto(). Setiap
     * attachment Submitted dari tipe itu ditandai lewat
     * DocumentAttachmentService::markApproved() di dalam
     * runWith(scope entry, aktor); yang sudah Approved (dan
     * status lain) dilewati diam-diam; backup_quantity tidak
     * disentuh.
     */
    public function markRequiredPhotosApproved(ProgressEntry $entry, int $actorId): void
    {
        $types = self::ALWAYS_REQUIRED_PHOTO_TYPES;

        if ($this->requiresBeforePhoto($entry)) {
            $types[] = 'photo_before';
        }

        // Fetch dan penandaan sama-sama dalam runWith(scope
        // entry, aktor) yang sama (fix round 1/5): tidak ada
        // bacaan Submitted di luar scope entry.
        $this->companyContext->runWith(
            (int) $entry->company_id,
            $entry->branch_id !== null ? (int) $entry->branch_id : null,
            $actorId,
            function () use ($entry, $types, $actorId): void {
                $attachments = DocumentAttachment::query()
                    ->where('attachable_type', ProgressEntry::class)
                    ->where('attachable_id', (int) $entry->id)
                    ->whereIn('type', $types)
                    ->where('status', DocumentAttachment::STATUS_SUBMITTED)
                    ->orderBy('id')
                    ->get();

                foreach ($attachments as $attachment) {
                    $this->attachmentService->markApproved((int) $attachment->id, $actorId);
                }
            },
        );
    }

    /**
     * Entry untuk penempelan bukti BARU: tanpa global scope
     * konteks ambient tetapi mengecualikan trashed — entry
     * terarsip tidak dapat menerima bukti baru (pola anti-arsip
     * findEntry service Field existing).
     */
    private function findProgressEntry(int $progressEntryId): ProgressEntry
    {
        return ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($progressEntryId);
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

    /**
     * Precondition K8: entry wajib Draft dan laporan induk
     * Draft|Submitted (bukan Locked/hilang) — di luar itu bukti
     * tidak dapat dilampirkan lagi.
     *
     * @throws DomainException PROGRESS_EVIDENCE_NOT_ATTACHABLE
     */
    private function assertEntryAttachable(ProgressEntry $entry): void
    {
        if ($entry->status !== ProgressEntry::STATUS_DRAFT) {
            throw new DomainException('PROGRESS_EVIDENCE_NOT_ATTACHABLE');
        }

        $report = $this->findDailyReport($entry);

        if ($report === null || ! in_array($report->status, [
            DailyReport::STATUS_DRAFT,
            DailyReport::STATUS_SUBMITTED,
        ], true)) {
            throw new DomainException('PROGRESS_EVIDENCE_NOT_ATTACHABLE');
        }
    }

    /**
     * @throws ValidationException field type memuat daftar pilihan
     */
    private function assertEvidenceType(string $type): void
    {
        if (! in_array($type, self::EVIDENCE_TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => ['Jenis bukti progres tidak valid. Pilihan: '.implode(', ', self::EVIDENCE_TYPES).'.'],
            ]);
        }
    }

    private function assertWithinStrictScope(User $actor, Project $project): void
    {
        if (! $this->withinScope($actor, $project)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada bukti progres.');
        }
    }
}
