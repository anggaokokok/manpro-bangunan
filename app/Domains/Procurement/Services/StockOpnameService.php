<?php

namespace App\Domains\Procurement\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\StockOpname;
use App\Domains\Procurement\Models\StockOpnameLine;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat opname gudang dan transisi lifecycle-nya:
 * Draft -> Finalized. Opname gudang murni stok (spec §6d — bukan
 * opname pekerjaan/progress Tahap 5 dan bukan subjek
 * ApprovalService); tidak ada penomoran dokumen pada opname.
 * Draft tidak menggerakkan stok maupun saldo apa pun; saldo hanya
 * lahir lewat movement adjustment bertanda yang ditulis
 * `finalize()` lewat StockService::recordAdjustment — saldo tidak
 * pernah ditulis langsung dari service ini.
 *
 * Snapshot `system_quantity` per baris diisi saat baris ditulis
 * dari `StockService::onHandQuantity` pool-nya, dan diperbarui
 * saat finalize dari saldo ledger terkini sebelum delta dihitung:
 * movement antara Draft dan finalize tidak membuat delta basi
 * (Interfaces Task 8; bacaan snapshot konsisten dengan
 * variance = counted - system_on_hand_at_finalize).
 *
 * Keunikan opname OPEN (C-11): tidak boleh ada dua opname Draft
 * untuk proyek yang sama pada saat bersamaan. Unique nullable
 * PostgreSQL tidak menegakkan baris null dan tidak ada kolom
 * penanda open, sehingga `createDraft` memeriksa manual di dalam
 * transaksi sesudah baris proyek dikunci `lockForUpdate` (pola
 * `StockService::lockProject`) dan SEBELUM tulis apa pun; opname
 * yang sudah Finalized tidak memblokir opname berikutnya.
 * Pelanggaran ditolak `STOCK_OPNAME_ALREADY_OPEN` — kode mengikuti
 * pola kode already-open existing (`APPROVAL_ALREADY_PENDING`,
 * `SHOP_DRAWING_ALREADY_PENDING`); brief/ruling tidak menamai kode
 * ini, dinyatakan eksplisit di sini dan di-pin test.
 *
 * Duplikat pool dalam satu opname adalah material + currency
 * (pool proyek x material x mata uang mengikuti
 * `StockService::onHandQuantity`); `rab_item_id` pada baris
 * opname adalah atribusi saja, bukan dimensi pool — dua baris
 * sepool yang hanya berbeda RabItem tetap duplikat dan ditolak
 * `STOCK_OPNAME_LINE_DUPLICATE`. Pemeriksaan manual service
 * adalah penegak utamanya karena unique DB memperlakukan
 * null berbeda di PostgreSQL (C-11; constraint DB
 * material+rab+currency tetap dipasang sebagai penegak kedua
 * yang lebih lemah untuk baris ber-RabItem).
 *
 * Urutan `finalize()` dikunci (Interfaces Task 8 persis):
 * 1) muat opname; scope strict; proyek tidak Closed; status wajib
 *    Draft else `STOCK_OPNAME_NOT_DRAFT`; wajib >= 1 baris else
 *    `STOCK_OPNAME_NO_LINES`;
 * 2) `PeriodLockService::ensureOpen` pada `opname_date` SEBELUM
 *    tulis apa pun (C-7) — gerbang yang sama persis (tanggal sama)
 *    yang diulang `recordAdjustment` di dalam transaksinya
 *    (fix Task 6), sehingga tidak ada pemeriksaan periode kedua
 *    dengan tanggal berbeda;
 * 3) satu `DB::transaction`: kunci baris proyek lalu header
 *    opname, periksa ulang scope/Closed/Draft; per baris hitung
 *    ulang `system_quantity` dari ledger saat ini, tulis kembali
 *    snapshot baris, hitung delta = counted - system; bila
 *    delta != 0 panggil `StockService::recordAdjustment` dengan
 *    rata-rata pool saat ini dan tanggal `opname_date`; delta nol
 *    tidak menulis movement; terakhir tulis Finalized +
 *    finalized_by/at dengan satu audit manual `finalized`
 *    (observer generik ditekan). Finalisasi kedua ditolak
 *    `STOCK_OPNAME_NOT_DRAFT`: adjustment tidak pernah terbit dua
 *    kali dari satu opname. Movement adjustment membawa audit
 *    observer generik `created` dari StockService (pola Task 6/7,
 *    tanpa audit manual tambahan di sini).
 *
 * Audit mengikuti observer generik pada create header; audit
 * generik baris ditekan sehingga pembuatan/penggantian baris dan
 * pembaruan snapshot finalize adalah bagian dari pembuatan/
 * perubahan header (pola GoodsReceiptService). Scope baca lenient,
 * mutasi strict; platform tanpa filter list (resource/policy).
 */
class StockOpnameService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly PeriodLockService $periodLockService,
        private readonly StockService $stockService,
    ) {}

    /**
     * Buat opname Draft untuk satu proyek, termasuk seluruh baris
     * awal dari `lines` (list<array{material_id, rab_item_id?,
     * currency_code, counted_quantity}>; boleh kosong — header
     * Draft tanpa baris ditolak nanti di `finalize()` dengan
     * `STOCK_OPNAME_NO_LINES`). `$data`: project_id, opname_date,
     * notes?, lines[]. Company/branch diturunkan dari proyek.
     * Pembuatan Draft tidak memanggil ensureOpen (gerbang periode
     * ada di finalize pada opname_date, C-7).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | STOCK_OPNAME_LINE_DUPLICATE | STOCK_OPNAME_ALREADY_OPEN
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila opname_date/currency_code/counted_quantity baris tidak valid
     */
    public function createDraft(array $data, User $actor): StockOpname
    {
        $project = $this->resolveProjectFromPayload($data, $actor);
        $this->assertProjectNotClosed($project);

        $opnameDate = $this->parseStrictDate($data['opname_date'] ?? null, 'opname_date', true);
        $lines = $this->resolveLines($data['lines'] ?? null, $project);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($project, $opnameDate, $lines, $notes, $actor): StockOpname {
                return DB::transaction(function () use ($project, $opnameDate, $lines, $notes, $actor): StockOpname {
                    // Keputusan otoritatif pada proyek terkunci
                    // (pola StockService::lockProject): dua
                    // createDraft konkuren untuk proyek yang sama
                    // terserialisasi di sini, sehingga pemeriksaan
                    // satu opname OPEN (C-11) tidak dapat balapan.
                    $lockedProject = $this->lockProject((int) $project->id);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertNoOpenOpnameForProject((int) $lockedProject->id);

                    $stockOpname = StockOpname::create([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => (int) $lockedProject->id,
                        'opname_date' => $opnameDate,
                        'status' => StockOpname::STATUS_DRAFT,
                        'finalized_by' => null,
                        'finalized_at' => null,
                        'notes' => $notes,
                    ]);

                    foreach ($lines as $line) {
                        $this->createLine($stockOpname, $line);
                    }

                    return $stockOpname;
                });
            },
        );
    }

    /**
     * Ganti seluruh baris opname Draft dari `lines`
     * (list<array{material_id, rab_item_id?, currency_code,
     * counted_quantity}>). Header (proyek/tanggal/catatan) tidak
     * berubah. Snapshot `system_quantity` baris baru dihitung dari
     * saldo ledger saat baris ditulis.
     *
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws AuthorizationException Bila aktor di luar scope strict opname
     * @throws DomainException PROJECT_CLOSED | STOCK_OPNAME_NOT_DRAFT | MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | STOCK_OPNAME_LINE_DUPLICATE
     * @throws ModelNotFoundException Bila opname tidak ada/terarsip
     * @throws ValidationException Bila currency_code/counted_quantity baris tidak valid
     */
    public function replaceLines(int $stockOpnameId, array $lines, User $actor): StockOpname
    {
        $stockOpname = $this->findStockOpname($stockOpnameId);
        $this->assertWithinStrictScope($actor, $stockOpname);
        $project = $this->findProject((int) $stockOpname->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($stockOpname);

        $resolvedLines = $this->resolveLines($lines, $project);

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $stockOpname->company_id,
            $stockOpname->branch_id !== null ? (int) $stockOpname->branch_id : null,
            $actorId,
            function () use ($stockOpnameId, $actor, $resolvedLines): StockOpname {
                return DB::transaction(function () use ($stockOpnameId, $actor, $resolvedLines): StockOpname {
                    // Keputusan otoritatif pada instance terkunci.
                    $locked = $this->lockStockOpname($stockOpnameId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);

                    foreach ($locked->lines()->get() as $oldLine) {
                        // Penggantian baris adalah bagian perubahan
                        // draft header, bukan perubahan tersendiri.
                        // forceDelete (bukan soft delete): baris lama
                        // adalah working set Draft yang diganti utuh,
                        // dan unique DB pool menempati kunci yang sama
                        // untuk baris pengganti sepool.
                        $oldLine->suppressNextAuditLog();
                        $oldLine->forceDelete();
                    }

                    foreach ($resolvedLines as $line) {
                        $this->createLine($locked, $line);
                    }

                    return $locked;
                });
            },
        );
    }

    /**
     * Finalisasi opname Draft: urutan dikunci Interfaces — scope/
     * Closed/Draft/baris, ensureOpen pada opname_date sebelum
     * tulis, lalu satu transaksi terkunci yang menghitung ulang
     * snapshot sistem per baris dan menulis adjustment per delta
     * non-nol lewat StockService::recordAdjustment. Lihat docblock
     * class untuk urutan lengkap.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict opname
     * @throws DomainException PROJECT_CLOSED | STOCK_OPNAME_NOT_DRAFT | STOCK_OPNAME_NO_LINES | PERIOD_CLOSED | PERIOD_NOT_DEFINED | STOCK_INSUFFICIENT
     * @throws ModelNotFoundException Bila opname tidak ada/terarsip
     */
    public function finalize(int $stockOpnameId, User $actor): StockOpname
    {
        $stockOpname = $this->findStockOpname($stockOpnameId);
        $this->assertWithinStrictScope($actor, $stockOpname);
        $project = $this->findProject((int) $stockOpname->project_id);
        $this->assertProjectNotClosed($project);
        $this->assertDraft($stockOpname);

        if ($stockOpname->lines()->count() === 0) {
            throw new DomainException('STOCK_OPNAME_NO_LINES');
        }

        $opnameDate = $this->parseStrictDate($stockOpname->opname_date, 'opname_date', true);

        // Gerbang periode SEBELUM tulis apa pun (C-7; Review Focus
        // #4) pada tanggal yang sama dengan tanggal adjustment
        // yang akan ditulis recordAdjustment di dalam transaksinya.
        $this->periodLockService->ensureOpen(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $project->id,
            new DateTimeImmutable((string) $opnameDate),
        );

        $companyId = (int) $stockOpname->company_id;
        $branchId = $stockOpname->branch_id !== null ? (int) $stockOpname->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($stockOpnameId, $actor, $actorId, $opnameDate, $project): StockOpname {
                return DB::transaction(function () use ($stockOpnameId, $actor, $actorId, $opnameDate, $project): StockOpname {
                    // Urutan kunci konsisten dengan createDraft:
                    // baris proyek lebih dulu (pola lockProject),
                    // lalu header opname — dua finalize dan
                    // createDraft konkuren untuk proyek yang sama
                    // terserialisasi pada kunci proyek yang sama.
                    $lockedProject = $this->lockProject((int) $project->id);
                    $lockedHeader = $this->lockStockOpname($stockOpnameId);

                    $this->assertWithinStrictScope($actor, $lockedHeader);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertDraft($lockedHeader);

                    $lines = $lockedHeader->lines()->get();

                    if ($lines->isEmpty()) {
                        throw new DomainException('STOCK_OPNAME_NO_LINES');
                    }

                    $projectId = (int) $lockedProject->id;
                    $notes = 'Opname gudang #'.(int) $lockedHeader->id.' — penyesuaian selisih hitung fisik';

                    foreach ($lines as $line) {
                        $materialId = (int) $line->material_id;
                        $currencyCode = (string) $line->currency_code;

                        // Snapshot dihitung ulang dari ledger saat
                        // ini (bukan snapshot buat), lalu ditulis
                        // kembali ke baris sebelum delta dihitung.
                        $systemQuantity = $this->stockService->onHandQuantity($projectId, $materialId, $currencyCode);
                        $line->system_quantity = $systemQuantity;
                        $line->suppressNextAuditLog();
                        $line->save();

                        $delta = bcsub(
                            bcadd((string) $line->counted_quantity, '0', 4),
                            $systemQuantity,
                            4,
                        );

                        if (bccomp($delta, '0', 4) !== 0) {
                            $this->stockService->recordAdjustment(
                                $projectId,
                                $materialId,
                                $line->rab_item_id !== null ? (int) $line->rab_item_id : null,
                                $delta,
                                $this->stockService->averageCost($projectId, $materialId, $currencyCode),
                                $currencyCode,
                                (string) $opnameDate,
                                StockOpname::class,
                                (int) $lockedHeader->id,
                                $actor,
                                notes: $notes,
                            );
                        }
                        // Delta nol tidak menulis movement.
                    }

                    $beforeStatus = (string) $lockedHeader->status;
                    $lockedHeader->status = StockOpname::STATUS_FINALIZED;
                    $lockedHeader->finalized_by = $actorId;
                    $lockedHeader->finalized_at = now();
                    $lockedHeader->suppressNextAuditLog();
                    $lockedHeader->save();

                    $this->writeStockOpnameAudit($lockedHeader, 'finalized', ['status' => $beforeStatus], [
                        'status' => StockOpname::STATUS_FINALIZED,
                        'finalized_by' => $actorId,
                        'finalized_at' => $lockedHeader->finalized_at->format('Y-m-d H:i:s'),
                    ], $actorId);

                    return $lockedHeader;
                });
            },
        );
    }

    /**
     * Tulis satu baris opname milik header dengan snapshot sistem
     * awal dari saldo pool saat baris ditulis; audit generik baris
     * ditekan karena kelahiran baris adalah bagian pembuatan/
     * perubahan Draft header (pola GoodsReceiptService).
     *
     * @param  array{material: Material, rab_item_id: ?int, currency_code: string, counted_quantity: string}  $line
     */
    private function createLine(StockOpname $stockOpname, array $line): StockOpnameLine
    {
        $row = new StockOpnameLine([
            'company_id' => (int) $stockOpname->company_id,
            'branch_id' => $stockOpname->branch_id !== null ? (int) $stockOpname->branch_id : null,
            'stock_opname_id' => (int) $stockOpname->id,
            'material_id' => (int) $line['material']->id,
            'rab_item_id' => $line['rab_item_id'],
            'currency_code' => $line['currency_code'],
            'counted_quantity' => $line['counted_quantity'],
            'system_quantity' => $this->stockService->onHandQuantity(
                (int) $stockOpname->project_id,
                (int) $line['material']->id,
                $line['currency_code'],
            ),
        ]);
        $row->suppressNextAuditLog();
        $row->save();

        return $row;
    }

    /**
     * Validasi penuh daftar baris payload tanpa menulis apa pun
     * (dipakai createDraft dan replaceLines): material usable
     * se-scope proyek, RabItem bila terisi usable se-proyek,
     * currency non-kosong, counted_quantity skala 4 >= 0 pola field
     * `lines.{i}.counted_quantity` (bentuk eksponen ditolak sebelum
     * bcmath), dan pool (material + currency; RabItem hanya
     * atribusi) tidak duplikat dalam payload.
     * Daftar kosong sah di sini (header-only Draft); penolakan
     * tanpa baris hidup di finalize (`STOCK_OPNAME_NO_LINES`).
     *
     * @return list<array{material: Material, rab_item_id: ?int, currency_code: string, counted_quantity: string}>
     *
     * @throws DomainException MATERIAL_NOT_USABLE | RAB_ITEM_NOT_USABLE | STOCK_OPNAME_LINE_DUPLICATE
     * @throws ValidationException Bila baris/currency_code/counted_quantity tidak valid
     */
    private function resolveLines(mixed $rawLines, Project $project): array
    {
        if ($rawLines === null) {
            return [];
        }

        if (! is_array($rawLines)) {
            throw ValidationException::withMessages([
                'lines' => ['Baris opname tidak valid.'],
            ]);
        }

        $lines = [];
        $seenPools = [];

        foreach (array_values($rawLines) as $index => $rawLine) {
            if (! is_array($rawLine)) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => ['Baris opname tidak valid.'],
                ]);
            }

            $material = $this->resolveUsableMaterial($rawLine['material_id'] ?? null, $project);
            $rabItemId = $this->resolveOptionalRabItemId($rawLine['rab_item_id'] ?? null, $project);
            $currencyCode = $this->requireCurrencyCode($rawLine['currency_code'] ?? null, "lines.{$index}.currency_code");
            $countedQuantity = $this->requireNonNegativeCounted($rawLine['counted_quantity'] ?? null, "lines.{$index}.counted_quantity");

            // Kunci duplikat = pool material+currency saja: baris
            // kedua sepool yang hanya berbeda rab_item_id (atribusi)
            // tetap ditolak; snapshot/finalize selalu menghitung
            // total pool proyek x material x mata uang.
            $poolKey = (int) $material->id.'|'.$currencyCode;

            if (isset($seenPools[$poolKey])) {
                throw new DomainException('STOCK_OPNAME_LINE_DUPLICATE');
            }
            $seenPools[$poolKey] = true;

            $lines[] = [
                'material' => $material,
                'rab_item_id' => $rabItemId,
                'currency_code' => $currencyCode,
                'counted_quantity' => $countedQuantity,
            ];
        }

        return $lines;
    }

    /**
     * Proyek dari payload createDraft: field wajib divalidasi,
     * proyek ditemukan tanpa trashed, lalu scope strict aktor
     * terhadap proyek (pola StockService).
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveProjectFromPayload(array $data, User $actor): Project
    {
        if (! array_key_exists('project_id', $data) || $data['project_id'] === null || $data['project_id'] === '') {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib diisi.'],
            ]);
        }

        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail((int) $data['project_id']);

        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * Material usable untuk baris opname baru: ditemukan tanpa
     * trashed, aktif, se-company dengan proyek, dan cabangnya
     * kompatibel strict terhadap `branch_id` proyek (pola anti-
     * arsip StockService::resolveUsableMaterial).
     *
     * @throws DomainException MATERIAL_NOT_USABLE
     */
    private function resolveUsableMaterial(mixed $value, Project $project): Material
    {
        if ($value === null || $value === '' || is_bool($value) || ! is_numeric($value) || (int) $value <= 0) {
            throw new DomainException('MATERIAL_NOT_USABLE');
        }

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
     * RabItem opsional baris: atribusi saja (bukan dimensi pool —
     * hitung fisik selalu per pool proyek x material x mata uang);
     * kosong tetap null; terisi wajib usable se-proyek tidak
     * terarsip (pola StockService::resolveUsableRabItem).
     *
     * @throws DomainException RAB_ITEM_NOT_USABLE
     */
    private function resolveOptionalRabItemId(mixed $value, Project $project): ?int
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
     * Penegak satu opname OPEN per proyek (C-11): wajib dipanggil
     * di dalam transaksi sesudah baris proyek terkunci, sebelum
     * tulis apa pun. Opname Finalized (atau terarsip) tidak
     * memblokir.
     *
     * @throws DomainException STOCK_OPNAME_ALREADY_OPEN
     */
    private function assertNoOpenOpnameForProject(int $projectId): void
    {
        $hasOpen = StockOpname::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->where('status', StockOpname::STATUS_DRAFT)
            ->exists();

        if ($hasOpen) {
            throw new DomainException('STOCK_OPNAME_ALREADY_OPEN');
        }
    }

    /**
     * Mata uang pool baris: string non-kosong, dinormalisasi
     * uppercase (pola StockService::requireCurrencyCode dengan
     * nama field baris).
     *
     * @throws ValidationException
     */
    private function requireCurrencyCode(mixed $value, string $field): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw ValidationException::withMessages([
                $field => ['Mata uang wajib diisi.'],
            ]);
        }

        return strtoupper(trim($value));
    }

    /**
     * Jumlah hitung fisik wajib >= 0 skala 4. Bentuk eksponen dan
     * non-numerik ditolak SEBELUM bcmath (pola parser quantity
     * existing).
     *
     * @throws ValidationException
     */
    private function requireNonNegativeCounted(mixed $value, string $field): string
    {
        $normalized = $this->normalizeStrictDecimal($value, $field, 4, 'Jumlah hitung fisik wajib diisi berupa angka dan tidak boleh negatif.');

        if (bccomp($normalized, '0', 4) < 0) {
            throw ValidationException::withMessages([
                $field => ['Jumlah hitung fisik wajib diisi berupa angka dan tidak boleh negatif.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Normalisasi desimal ketat untuk input baru: hanya draf
     * desimal polos (`123`, `123.45`, `.5`, bertanda) sebagai
     * string, atau int/float asli. Bentuk eksponen ('1e3'),
     * pemisah ribuan, dan non-numerik ditolak ValidationException
     * per field sebelum bcmath (pola StockService).
     *
     * @throws ValidationException
     */
    private function normalizeStrictDecimal(mixed $value, string $field, int $scale, string $message): string
    {
        if (is_int($value)) {
            return bcadd((string) $value, '0', $scale);
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw ValidationException::withMessages([$field => [$message]]);
            }

            return bcadd(number_format($value, $scale, '.', ''), '0', $scale);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $trimmed) === 1) {
                return bcadd($trimmed, '0', $scale);
            }
        }

        throw ValidationException::withMessages([$field => [$message]]);
    }

    /**
     * Tanggal wajib parse ketat Y-m-d pola ScheduleService
     * (createFromFormat '!Y-m-d' + round-trip), atau opsional
     * bila $required false. Helper lax dilarang untuk input baru.
     *
     * @throws ValidationException
     */
    private function parseStrictDate(mixed $value, string $field, bool $required): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                throw ValidationException::withMessages([
                    $field => ["{$field} wajib diisi."],
                ]);
            }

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
            $field => ["{$field} harus berupa tanggal Y-m-d yang valid."],
        ]);
    }

    /**
     * @throws DomainException STOCK_OPNAME_NOT_DRAFT
     */
    private function assertDraft(StockOpname $stockOpname): void
    {
        if ($stockOpname->status !== StockOpname::STATUS_DRAFT) {
            throw new DomainException('STOCK_OPNAME_NOT_DRAFT');
        }
    }

    private function findStockOpname(int $stockOpnameId): StockOpname
    {
        return StockOpname::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($stockOpnameId);
    }

    /**
     * Ambil satu opname terkunci untuk mutasi konkuren-aman.
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockStockOpname(int $stockOpnameId): StockOpname
    {
        /** @var StockOpname */
        return StockOpname::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($stockOpnameId);
    }

    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * Ambil satu proyek terkunci untuk serialisasi penulis per
     * proyek (pola `StockService::lockProject`): dipakai
     * createDraft (pemeriksaan satu opname OPEN, C-11) dan
     * finalize (hitung ulang snapshot + adjustment per pool).
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockProject(int $projectId): Project
    {
        /** @var Project */
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch opname gudang.');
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
     * Tulis satu baris audit opname yang ter-scope company/branch
     * opname dengan aktor eksplisit, dalam runWith scope opname
     * (pola GoodsReceiptService::writeGoodsReceiptAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeStockOpnameAudit(StockOpname $stockOpname, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $stockOpname->company_id,
            $stockOpname->branch_id !== null ? (int) $stockOpname->branch_id : null,
            $actorId,
            function () use ($stockOpname, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    StockOpname::class,
                    (int) $stockOpname->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
