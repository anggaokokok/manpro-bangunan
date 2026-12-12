<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah MRQ dan transisi lifecycle-nya:
 * Draft -> Submitted -> Cancelled (cancel juga dari Draft).
 *
 * MRQ tidak memiliki approval chain (verifikasi §5.3: MRQ bukan
 * gate terkunci) dan service ini tidak memanggil ApprovalService.
 *
 * Urutan create mengikuti protokol P-12 (pola
 * DocumentTransmittalService::create): seluruh validasi — proyek
 * ditemukan & tidak terarsip, aktor se-scope strict, seluruh
 * baris (material usable, RabItem se-proyek, kuantitas > 0 skala
 * 4, tanggal kebutuhan parse ketat Y-m-d), dan guard proyek tidak
 * Closed — selesai SEBELUM nomor dialokasikan lewat
 * DocumentNumberService `purchase_request` (`at:` = required_date
 * baris pertama yang terisi, fallback now), dan alokasi itu
 * berjalan sebelum DB::transaction pembuatan header+baris
 * dibuka. Kegagalan validasi tidak membakar nomor; nomor yang
 * sudah teralokasi boleh hangus bila pembuatan sesudahnya gagal.
 *
 * Pemeriksaan baris (create & updateDraft, tanpa tulis apa pun):
 * `lines` tidak kosong (`PURCHASE_REQUEST_NO_LINES`); material
 * ditemukan tanpa trashed, `is_active`, se-company dengan proyek
 * dan cabangnya kompatibel strict terhadap `branch_id` proyek
 * (material terarsip/nonaktif tidak boleh masuk baris MRQ baru),
 * else `MATERIAL_NOT_USABLE`; `rab_item_id` bila terisi ditemukan
 * tanpa trashed, se-proyek dan se-company, else
 * `RAB_ITEM_NOT_USABLE` (status revisi induk tidak diperiksa);
 * `quantity` dinormalisasi bcmath skala 4 pola RabItem volume
 * dan wajib > 0 else ValidationException field
 * `lines.{i}.quantity`; `required_date` bila terisi wajib parse
 * ketat Y-m-d pola ScheduleService::parseDate else
 * ValidationException field `lines.{i}.required_date` (helper
 * lax ContractService::normalizeDate dilarang untuk input baru).
 * `unit_id` baris adalah snapshot `Material.unit_id`, bukan
 * input bebas.
 *
 * updateDraft hanya untuk Draft (`PURCHASE_REQUEST_NOT_DRAFT`):
 * validasi penuh yang sama, lalu satu transaksi mengganti
 * seluruh baris (hapus baris lama, tulis baru; nomor tidak
 * berubah). Proyek header tidak dapat diubah lewat updateDraft;
 * `notes` boleh diubah bila kuncinya ada pada payload.
 *
 * submit hanya dari Draft, cancel hanya dari Draft/Submitted
 * (pelanggaran memakai `PURCHASE_REQUEST_INVALID_TRANSITION`).
 * Cancel juga ditolak dengan kode yang sama (fail-closed) bila
 * ada baris PO pada PO berstatus selain Cancelled (Draft/Issued/
 * Completed) yang merujuk baris MRQ mana pun milik MRQ ini —
 * MRQ ber-PO aktif tidak dapat di-cancel.
 * Setiap transisi menulis tepat satu baris audit manual (event
 * `submitted`/`cancelled`) dengan audit generik observer ditekan
 * lewat suppressNextAuditLog() — pola transisi Tahap 1–3.
 * Pembuatan/penggantian baris adalah bagian dari pembuatan/
 * pengubahan draft header, bukan audit tersendiri: audit generik
 * baris ditekan dengan pola yang sama sehingga satu pembuatan/
 * perubahan MRQ tetap satu baris audit header (pola
 * DocumentTransmittalService).
 *
 * Mutator updateDraft/submit/cancel konkuren-aman (pola
 * DocumentTransmittalService): di awal DB::transaction
 * masing-masing, header dimuat ulang dengan lockForUpdate dan
 * seluruh cek otoritatif (scope/Closed/status) dijalankan ulang
 * pada instance terkunci sebelum mutasi+audit ditulis.
 *
 * Proyek Closed read-only: assertProjectNotClosed di setiap
 * titik masuk mutasi (create sebelum alokasi nomor; updateDraft,
 * submit, cancel sebelum tulis apa pun). Permission adalah
 * gerbang policy/resource; scope aktor di sini selalu
 * withinScope strict terhadap proyek/header.
 */
class PurchaseRequestService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly DocumentNumberService $documentNumberService,
    ) {}

    /**
     * Buat MRQ Draft untuk proyek, termasuk seluruh baris awal
     * dari `lines` (list<array{material_id, rab_item_id?,
     * quantity, required_date?, notes?}>).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PURCHASE_REQUEST_NO_LINES | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila field baris wajib tidak valid
     */
    public function create(array $data, User $actor): PurchaseRequest
    {
        $project = $this->resolveProjectForCreate($data, $actor);

        // Seluruh validasi baris SEBELUM nomor dialokasikan (P-12).
        $lines = $this->resolveLines($data['lines'] ?? null, $project);

        $this->assertProjectNotClosed($project);

        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        $at = $this->firstRequiredDate($lines);

        // Nomor dialokasikan SEBELUM transaksi pembuatan dibuka (P-12).
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'purchase_request',
                at: $at,
            ),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'number' => $number,
            'status' => PurchaseRequest::STATUS_DRAFT,
            'requested_by' => $actorId,
            'submitted_at' => null,
            'notes' => $notes,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($attributes, $lines): PurchaseRequest {
                return DB::transaction(static function () use ($attributes, $lines): PurchaseRequest {
                    $purchaseRequest = PurchaseRequest::create($attributes);

                    foreach ($lines as $line) {
                        static::createLine($purchaseRequest, $line);
                    }

                    return $purchaseRequest;
                });
            },
        );
    }

    /**
     * Ganti seluruh baris MRQ Draft (dan `notes` bila kuncinya ada
     * pada payload; proyek header tidak berubah, nomor tidak
     * berubah). Baris lama dihapus, baris baru ditulis dalam satu
     * transaksi yang sama.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | PURCHASE_REQUEST_NOT_DRAFT | PURCHASE_REQUEST_NO_LINES | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE
     * @throws ModelNotFoundException Bila header tidak ada/terarsip
     * @throws ValidationException Bila field baris wajib tidak valid
     */
    public function updateDraft(int $purchaseRequestId, array $data, User $actor): PurchaseRequest
    {
        $purchaseRequest = $this->findPurchaseRequest($purchaseRequestId);
        $this->assertWithinStrictScope($actor, $purchaseRequest);
        $project = $this->findProject((int) $purchaseRequest->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($purchaseRequest);

        $lines = $this->resolveLines($data['lines'] ?? null, $project);
        $notesPresent = array_key_exists('notes', $data);
        $notes = $notesPresent ? $this->normalizeNullableText($data['notes']) : null;

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $purchaseRequest->company_id,
            $purchaseRequest->branch_id !== null ? (int) $purchaseRequest->branch_id : null,
            $actorId,
            function () use ($purchaseRequestId, $actor, $lines, $notesPresent, $notes): PurchaseRequest {
                return DB::transaction(function () use ($purchaseRequestId, $actor, $lines, $notesPresent, $notes): PurchaseRequest {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockPurchaseRequest($purchaseRequestId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);

                    if ($notesPresent) {
                        $locked->notes = $notes;
                        $locked->save();
                    }

                    foreach ($locked->lines()->get() as $oldLine) {
                        // Penggantian baris adalah bagian perubahan
                        // draft header, bukan perubahan tersendiri.
                        $oldLine->suppressNextAuditLog();
                        $oldLine->delete();
                    }

                    foreach ($lines as $line) {
                        static::createLine($locked, $line);
                    }

                    return $locked;
                });
            },
        );
    }

    /**
     * Ajukan MRQ: Draft -> Submitted (+submitted_at), tepat satu
     * baris audit manual event `submitted`. Baris membeku sesudah
     * ini.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | PURCHASE_REQUEST_INVALID_TRANSITION
     * @throws ModelNotFoundException Bila header tidak ada/terarsip
     */
    public function submit(int $purchaseRequestId, User $actor): PurchaseRequest
    {
        $purchaseRequest = $this->findPurchaseRequest($purchaseRequestId);
        $this->assertWithinStrictScope($actor, $purchaseRequest);
        $this->assertProjectNotClosed($this->findProject((int) $purchaseRequest->project_id));

        if ($purchaseRequest->status !== PurchaseRequest::STATUS_DRAFT) {
            throw new DomainException('PURCHASE_REQUEST_INVALID_TRANSITION');
        }

        $actorId = (int) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($purchaseRequestId, $actor, $actorId): PurchaseRequest {
            // Muat ulang header terkunci dan jalankan ulang cek
            // otoritatif: submit konkuren kedua gagal di sini,
            // bukan menulis audit `submitted` ganda.
            $locked = $this->lockPurchaseRequest($purchaseRequestId);
            $this->assertWithinStrictScope($actor, $locked);
            $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));

            if ($locked->status !== PurchaseRequest::STATUS_DRAFT) {
                throw new DomainException('PURCHASE_REQUEST_INVALID_TRANSITION');
            }

            $beforeStatus = (string) $locked->status;

            $locked->status = PurchaseRequest::STATUS_SUBMITTED;
            $locked->submitted_at = now();
            $locked->suppressNextAuditLog();
            $locked->save();

            $this->writeAudit($locked, 'submitted', ['status' => $beforeStatus], [
                'status' => PurchaseRequest::STATUS_SUBMITTED,
                'submitted_at' => $locked->submitted_at->format('Y-m-d H:i:s'),
            ], $actorId);

            return $locked;
        });
    }

    /**
     * Batalkan MRQ: Draft/Submitted -> Cancelled, tepat satu
     * baris audit manual event `cancelled`. Baris MRQ berstatus
     * Cancelled tidak dapat dirujuk submittal/PO baru (Task 2–3).
     * Cancel ditolak fail-closed (`PURCHASE_REQUEST_INVALID_TRANSITION`,
     * kode transisi cancel existing) bila sudah dirujuk baris PO
     * pada PO selain Cancelled — lihat docblock class.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | PURCHASE_REQUEST_INVALID_TRANSITION
     * @throws ModelNotFoundException Bila header tidak ada/terarsip
     */
    public function cancel(int $purchaseRequestId, User $actor): PurchaseRequest
    {
        $purchaseRequest = $this->findPurchaseRequest($purchaseRequestId);
        $this->assertWithinStrictScope($actor, $purchaseRequest);
        $this->assertProjectNotClosed($this->findProject((int) $purchaseRequest->project_id));

        if ($purchaseRequest->status !== PurchaseRequest::STATUS_DRAFT
            && $purchaseRequest->status !== PurchaseRequest::STATUS_SUBMITTED) {
            throw new DomainException('PURCHASE_REQUEST_INVALID_TRANSITION');
        }

        $this->assertNotReferencedByNonCancelledPurchaseOrder($purchaseRequest);

        $actorId = (int) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($purchaseRequestId, $actor, $actorId): PurchaseRequest {
            // Muat ulang header terkunci dan jalankan ulang cek
            // otoritatif, pola submit/transmittal.
            $locked = $this->lockPurchaseRequest($purchaseRequestId);
            $this->assertWithinStrictScope($actor, $locked);
            $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));

            if ($locked->status !== PurchaseRequest::STATUS_DRAFT
                && $locked->status !== PurchaseRequest::STATUS_SUBMITTED) {
                throw new DomainException('PURCHASE_REQUEST_INVALID_TRANSITION');
            }

            // Guard rujukan PO dijalankan ulang pada instance
            // terkunci (keputusan otoritatif di dalam transaksi).
            $this->assertNotReferencedByNonCancelledPurchaseOrder($locked);

            $beforeStatus = (string) $locked->status;

            $locked->status = PurchaseRequest::STATUS_CANCELLED;
            $locked->suppressNextAuditLog();
            $locked->save();

            $this->writeAudit($locked, 'cancelled', ['status' => $beforeStatus], [
                'status' => PurchaseRequest::STATUS_CANCELLED,
            ], $actorId);

            return $locked;
        });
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

        // Lookup tanpa global scope konteks ambient: keputusan scope
        // diambil withinScope terhadap aktor eksplisit di sini.
        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail((int) $data['project_id']);

        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * Validasi penuh daftar baris tanpa menulis apa pun (dipakai
     * create dan updateDraft). Mengembalikan baris ter-resolve
     * siap tulis; `unit_id` diambil dari material ter-resolve.
     *
     * @return list<array{material: Material, rab_item_id: ?int, quantity: string, required_date: ?string, notes: ?string}>
     *
     * @throws DomainException PURCHASE_REQUEST_NO_LINES | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE
     * @throws ValidationException Bila quantity/tanggal baris tidak valid
     */
    private function resolveLines(mixed $rawLines, Project $project): array
    {
        if (! is_array($rawLines) || $rawLines === []) {
            throw new DomainException('PURCHASE_REQUEST_NO_LINES');
        }

        $lines = [];

        foreach (array_values($rawLines) as $index => $rawLine) {
            if (! is_array($rawLine)) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => ['Baris MRQ tidak valid.'],
                ]);
            }

            $material = $this->resolveUsableMaterial($rawLine['material_id'] ?? null, $project);

            $lines[] = [
                'material' => $material,
                'rab_item_id' => $this->resolveRabItemId($rawLine['rab_item_id'] ?? null, $project),
                'quantity' => $this->requirePositiveQuantity($rawLine['quantity'] ?? null, "lines.{$index}.quantity"),
                'required_date' => $this->parseRequiredDate($rawLine['required_date'] ?? null, "lines.{$index}.required_date"),
                'notes' => $this->normalizeNullableText($rawLine['notes'] ?? null),
            ];
        }

        return $lines;
    }

    /**
     * Material usable untuk baris MRQ baru: ditemukan tanpa
     * trashed, aktif, se-company dengan proyek, dan cabangnya
     * kompatibel strict terhadap `branch_id` proyek (bila proyek
     * terikat cabang, material wajib cabang yang sama; material
     * level-company tidak lolos strict).
     *
     * @throws DomainException MATERIAL_NOT_USABLE
     */
    private function resolveUsableMaterial(mixed $value, Project $project): Material
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas SoftDeletingScope, jadi
        // whereNull('deleted_at') eksplisit menolak material terarsip.
        $material = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($material === null
            || ! $material->is_active
            || (int) $material->company_id !== (int) $project->company_id) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        $materialBranchId = $material->branch_id !== null ? (int) $material->branch_id : null;

        if ($project->branch_id !== null && $materialBranchId !== (int) $project->branch_id) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

        return $material;
    }

    /**
     * RabItem rujukan opsional: bila terisi wajib ditemukan tanpa
     * trashed, se-proyek dengan proyek header, dan se-company.
     * Status revisi induk sengaja tidak diperiksa (Global
     * Constraints Tahap 4).
     *
     * @throws DomainException RAB_ITEM_NOT_USABLE
     */
    private function resolveRabItemId(mixed $value, Project $project): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('RAB_ITEM_NOT_USABLE');
        }

        $rabItem = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $value);

        if ($rabItem === null
            || (int) $rabItem->project_id !== (int) $project->id
            || (int) $rabItem->company_id !== (int) $project->company_id) {
            throw new DomainException('RAB_ITEM_NOT_USABLE');
        }

        return (int) $rabItem->id;
    }

    /**
     * Kuantitas wajib numerik, dinormalisasi bcmath skala 4 pola
     * RabItem volume (adaptasi requireNonNegativeDecimal
     * RabRevisionService), dan wajib > 0.
     *
     * @throws ValidationException
     */
    private function requirePositiveQuantity(mixed $value, string $field): string
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value)) {
            throw ValidationException::withMessages([
                $field => ['Kuantitas wajib diisi dan lebih besar dari nol.'],
            ]);
        }

        // String eksponen ('1e3') lolos is_numeric tetapi ditolak
        // bcadd (ValueError); lewatkan lewat jalur float seperti
        // nilai int/float asli.
        $stringValue = is_int($value) || is_float($value)
            || (is_string($value) && preg_match('/^[+-]?(\d+\.?\d*|\.\d+)[eE][+-]?\d+$/', trim($value)) === 1)
            ? number_format((float) $value, 4, '.', '')
            : trim((string) $value);

        $normalized = bcadd($stringValue, '0', 4);

        if (bccomp($normalized, '0', 4) <= 0) {
            throw ValidationException::withMessages([
                $field => ['Kuantitas wajib diisi dan lebih besar dari nol.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Tanggal kebutuhan opsional: bila terisi wajib parse ketat
     * Y-m-d pola ScheduleService::parseDate (createFromFormat
     * '!Y-m-d' + round-trip). Helper lax
     * ContractService::normalizeDate dilarang untuk input baru.
     *
     * @throws ValidationException
     */
    private function parseRequiredDate(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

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
            $field => ['Tanggal kebutuhan harus berformat Y-m-d.'],
        ]);
    }

    /**
     * Tanggal kebutuhan pertama yang terisi dari baris ter-resolve
     * sebagai titik tahun penomoran; null = fallback now di
     * DocumentNumberService.
     *
     * @param  list<array{required_date: ?string}>  $lines
     */
    private function firstRequiredDate(array $lines): ?DateTimeImmutable
    {
        foreach ($lines as $line) {
            if (($line['required_date'] ?? null) !== null) {
                return new DateTimeImmutable((string) $line['required_date']);
            }
        }

        return null;
    }

    /**
     * Tulis satu baris MRQ milik header; audit generik baris
     * ditekan karena kelahiran baris adalah bagian pembuatan/
     * pengubahan draft header (pola transmittal).
     *
     * @param  array{material: Material, rab_item_id: ?int, quantity: string, required_date: ?string, notes: ?string}  $line
     */
    private static function createLine(PurchaseRequest $purchaseRequest, array $line): void
    {
        $row = new PurchaseRequestLine([
            'company_id' => (int) $purchaseRequest->company_id,
            'branch_id' => $purchaseRequest->branch_id !== null ? (int) $purchaseRequest->branch_id : null,
            'purchase_request_id' => (int) $purchaseRequest->id,
            'material_id' => (int) $line['material']->id,
            'rab_item_id' => $line['rab_item_id'],
            // Snapshot satuan dari material saat baris dibuat.
            'unit_id' => (int) $line['material']->unit_id,
            'quantity' => $line['quantity'],
            'required_date' => $line['required_date'],
            'notes' => $line['notes'],
        ]);
        $row->suppressNextAuditLog();
        $row->save();
    }

    /**
     * Guard cancel MRQ ber-PO: tolak bila ada baris PO tidak
     * terarsip pada PO (tidak terarsip lewat relasi) berstatus
     * selain Cancelled (Draft/Issued/Completed — pola query
     * `whereHas purchaseOrder status != Cancelled` di
     * PurchaseOrderService) yang `purchase_request_line_id`-nya
     * menunjuk baris MRQ mana pun milik MRQ ini. Id baris MRQ
     * diambil tanpa filter terarsip agar rujukan apa pun tetap
     * terdeteksi (fail-closed). Penolakan memakai
     * `PURCHASE_REQUEST_INVALID_TRANSITION` — kode transisi
     * cancel MRQ existing yang paling dekat, tanpa kode baru.
     *
     * @throws DomainException PURCHASE_REQUEST_INVALID_TRANSITION
     */
    private function assertNotReferencedByNonCancelledPurchaseOrder(PurchaseRequest $purchaseRequest): void
    {
        $requestLineIds = PurchaseRequestLine::query()
            ->withoutGlobalScopes()
            ->where('purchase_request_id', (int) $purchaseRequest->id)
            ->pluck('id');

        if ($requestLineIds->isEmpty()) {
            return;
        }

        $referenced = PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('purchase_order_lines.deleted_at')
            ->whereIn('purchase_request_line_id', $requestLineIds)
            ->whereHas('purchaseOrder', static function (Builder $query): void {
                $query->where('status', '!=', PurchaseOrder::STATUS_CANCELLED);
            })
            ->exists();

        if ($referenced) {
            throw new DomainException('PURCHASE_REQUEST_INVALID_TRANSITION');
        }
    }

    /**
     * @throws DomainException PURCHASE_REQUEST_NOT_DRAFT
     */
    private function assertDraft(PurchaseRequest $purchaseRequest): void
    {
        if ($purchaseRequest->status !== PurchaseRequest::STATUS_DRAFT) {
            throw new DomainException('PURCHASE_REQUEST_NOT_DRAFT');
        }
    }

    private function findPurchaseRequest(int $purchaseRequestId): PurchaseRequest
    {
        return PurchaseRequest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($purchaseRequestId);
    }

    /**
     * Ambil satu header terkunci untuk mutator konkuren-aman
     * (pola DocumentTransmittalService::lockTransmittal). Wajib
     * dipanggil di dalam DB::transaction.
     */
    private function lockPurchaseRequest(int $purchaseRequestId): PurchaseRequest
    {
        /** @var PurchaseRequest */
        return PurchaseRequest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($purchaseRequestId);
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient: hanya
        // dibaca statusnya oleh AssertsProjectNotClosed.
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch MRQ.');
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

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch
     * header dan beraktor $actorId, apa pun CompanyContext
     * pemanggil saat ini (pola DocumentTransmittalService).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(PurchaseRequest $purchaseRequest, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $purchaseRequest->company_id,
            $purchaseRequest->branch_id !== null ? (int) $purchaseRequest->branch_id : null,
            $actorId,
            function () use ($purchaseRequest, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    PurchaseRequest::class,
                    (int) $purchaseRequest->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
