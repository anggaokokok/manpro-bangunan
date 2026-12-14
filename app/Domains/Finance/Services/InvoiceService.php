<?php

namespace App\Domains\Finance\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Models\InvoiceLine;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis dokumen termin `Invoice`/`InvoiceLine`:
 * Draft lahir dari OpnamePeriod Approved lewat `createDraft()`
 * (Task 2); submit bernomor P-12 + approval lewat
 * `submitForApproval()` dan gerbang Paid §7.3 lewat
 * `transitionToPaidIfSettled()` (Task 3) pada service yang sama.
 * Domain Finance membaca OpnamePeriod/ProgressEntry
 * read-only dan tidak pernah menulis tabel domain lain.
 *
 * Hitungan termin dikunci: eligibilitas per RabItem dihitung
 * ULANG dari Σ `period_volume` entry Approved yang opname
 * periodenya ber-`period_end` ≤ pemicu (bcadd skala 4; approval
 * di luar urutan tidak dapat mendobel atau menghapus catch-up),
 * dikurangi `prior_gross` termin mengikat ber-`period_end` <
 * pemicu. Satu `DB::transaction` dalam `runWith(scope proyek,
 * aktor)` mengunci baris proyek `lockForUpdate` paling pertama;
 * seluruh bacaan penjaga dibuat ulang dari angka terkunci —
 * gross negatif atau Σ gross mengikat semua pemicu + kandidat
 * melampaui kumulatif Approved terbaru item menolak dengan
 * `INVOICE_GROSS_EXCEEDS_ELIGIBLE`, seluruh item gross nol
 * menolak `INVOICE_NO_ELIGIBLE_PROGRESS`, dan Σ gross header
 * mengikat + kandidat melampaui `Contract::currentValue()`
 * menolak `INVOICE_EXCEEDS_CONTRACT_VALUE`, semuanya tanpa
 * baris. Draft tidak bernomor dan tidak membuka gerbang
 * periode apa pun. Pembuatan termin adalah tepat satu audit
 * generik `created` pada header; audit baris ditekan.
 *
 * Semua method mutasi memuat record tanpa global scope
 * (anti-trashed) lalu memeriksa scope strict aktor terhadap
 * proyek + proyek tidak Closed sebelum tulis/`storeFile` apa
 * pun. Scope tulis strict; baca lenient di policy/resource.
 */
class InvoiceService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * Status invoice yang masih boleh menerima berkas gate dan
     * perubahan info faktur pajak.
     *
     * @var list<string>
     */
    private const ATTACHABLE_STATUSES = [
        Invoice::STATUS_DRAFT,
        Invoice::STATUS_REJECTED,
        Invoice::STATUS_SUBMITTED,
        Invoice::STATUS_APPROVED,
    ];

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly DocumentAttachmentService $attachmentService,
        private readonly AuditLogger $auditLogger,
        private readonly ApprovalService $approvalService,
        private readonly ApprovalConfigService $approvalConfigService,
        private readonly DocumentNumberService $documentNumberService,
        private readonly PeriodLockService $periodLockService,
    ) {}

    /**
     * Buat Draft termin dari satu OpnamePeriod Approved pemicu.
     * `$data`: opname_period_id, invoice_date, tax_invoice_number?,
     * tax_invoice_date?, notes?
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | INVOICE_OPNAME_NOT_APPROVED | INVOICE_CONTRACT_REQUIRED | INVOICE_NO_ELIGIBLE_PROGRESS | INVOICE_GROSS_EXCEEDS_ELIGIBLE | INVOICE_EXCEEDS_CONTRACT_VALUE
     * @throws ModelNotFoundException Bila opname/proyek tidak ada atau terarsip
     * @throws ValidationException Bila invoice_date/tax_invoice_date tidak ketat Y-m-d
     */
    public function createDraft(array $data, User $actor): Invoice
    {
        $opname = $this->findOpname($data['opname_period_id'] ?? null);
        $project = $this->findProject((int) $opname->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if ($opname->status !== OpnamePeriod::STATUS_APPROVED) {
            throw new DomainException('INVOICE_OPNAME_NOT_APPROVED');
        }

        if ($this->findContractForProject((int) $project->id) === null) {
            throw new DomainException('INVOICE_CONTRACT_REQUIRED');
        }

        $invoiceDate = $this->parseDate($data['invoice_date'] ?? null, 'invoice_date');
        $taxInvoiceNumber = $this->normalizeNullableText($data['tax_invoice_number'] ?? null);
        $taxInvoiceDate = $this->resolveTaxInvoiceDate($data['tax_invoice_date'] ?? null);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $projectId = (int) $project->id;
        $opnameId = (int) $opname->id;
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $opnameId, $invoiceDate, $taxInvoiceNumber, $taxInvoiceDate, $notes, $actor): Invoice {
                return DB::transaction(function () use ($projectId, $opnameId, $invoiceDate, $taxInvoiceNumber, $taxInvoiceDate, $notes, $actor): Invoice {
                    // Kunci proyek paling pertama: seluruh bacaan
                    // penjaga sesudah ini dari angka terkunci.
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);

                    $lockedOpname = $this->findOpname($opnameId);
                    if ($lockedOpname->status !== OpnamePeriod::STATUS_APPROVED
                        || (int) $lockedOpname->project_id !== $projectId) {
                        throw new DomainException('INVOICE_OPNAME_NOT_APPROVED');
                    }

                    $contract = $this->findContractForProject($projectId);
                    if ($contract === null) {
                        throw new DomainException('INVOICE_CONTRACT_REQUIRED');
                    }

                    $retentionPercentSnapshot = bcadd((string) $contract->retention_percent, '0', 2);
                    $contractCurrentValue = $contract->currentValue();
                    $triggerPeriodEnd = $this->periodEndString($lockedOpname);

                    $candidate = $this->computeCandidateLines($projectId, $triggerPeriodEnd, $retentionPercentSnapshot);

                    $bindingHeaderGross = $this->bindingHeaderGross($projectId);
                    if (bccomp(bcadd($bindingHeaderGross, $candidate['total_gross'], 2), $contractCurrentValue, 2) > 0) {
                        throw new DomainException('INVOICE_EXCEEDS_CONTRACT_VALUE');
                    }

                    $invoice = Invoice::create([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'contract_id' => (int) $contract->id,
                        'opname_period_id' => $opnameId,
                        'number' => null,
                        'status' => Invoice::STATUS_DRAFT,
                        'invoice_date' => $invoiceDate,
                        'currency_code' => strtoupper(trim((string) $lockedProject->currency_code)),
                        'retention_percent_snapshot' => $retentionPercentSnapshot,
                        'contract_current_value_snapshot' => $contractCurrentValue,
                        'gross_amount' => $candidate['total_gross'],
                        'retention_amount' => $candidate['total_retention'],
                        'net_amount' => $candidate['total_net'],
                        'tax_invoice_number' => $taxInvoiceNumber,
                        'tax_invoice_date' => $taxInvoiceDate,
                        'submitted_by' => null,
                        'submitted_at' => null,
                        'approved_by' => null,
                        'approved_at' => null,
                        'rejection_reason' => null,
                        'notes' => $notes,
                    ]);

                    foreach ($candidate['lines'] as $lineData) {
                        $line = new InvoiceLine($lineData + [
                            'company_id' => (int) $lockedProject->company_id,
                            'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                            'invoice_id' => (int) $invoice->id,
                        ]);
                        // Satu audit untuk pembuatan termin: header saja.
                        $line->suppressNextAuditLog();
                        $line->save();
                    }

                    return $invoice->load('lines');
                });
            },
        );
    }

    /**
     * Ubah field Draft termin: hanya invoice_date, info faktur
     * pajak, dan notes. Opname/kontrak/snapshot keuangan dan
     * seluruh baris beku — input untuknya pada `$data` diabaikan.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | INVOICE_NOT_DRAFT
     * @throws ModelNotFoundException Bila invoice/proyek tidak ada atau terarsip
     * @throws ValidationException Bila invoice_date/tax_invoice_date tidak ketat Y-m-d
     */
    public function updateDraft(int $invoiceId, array $data, User $actor): Invoice
    {
        $invoice = $this->findInvoice($invoiceId);
        $project = $this->findProject((int) $invoice->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $hasInvoiceDate = array_key_exists('invoice_date', $data);
        $invoiceDate = $hasInvoiceDate ? $this->parseDate($data['invoice_date'] ?? null, 'invoice_date') : null;
        $hasTaxNumber = array_key_exists('tax_invoice_number', $data);
        $taxInvoiceNumber = $hasTaxNumber ? $this->normalizeNullableText($data['tax_invoice_number'] ?? null) : null;
        $hasTaxDate = array_key_exists('tax_invoice_date', $data);
        $taxInvoiceDate = $hasTaxDate ? $this->resolveTaxInvoiceDate($data['tax_invoice_date'] ?? null) : null;
        $hasNotes = array_key_exists('notes', $data);
        $notes = $hasNotes ? $this->normalizeNullableText($data['notes'] ?? null) : null;

        return $this->companyContext->runWith(
            (int) $invoice->company_id,
            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($invoiceId, $actor, $hasInvoiceDate, $invoiceDate, $hasTaxNumber, $taxInvoiceNumber, $hasTaxDate, $taxInvoiceDate, $hasNotes, $notes): Invoice {
                return DB::transaction(function () use ($invoiceId, $actor, $hasInvoiceDate, $invoiceDate, $hasTaxNumber, $taxInvoiceNumber, $hasTaxDate, $taxInvoiceDate, $hasNotes, $notes): Invoice {
                    $locked = $this->lockInvoiceForWrite($invoiceId, $actor);

                    if ($locked->status !== Invoice::STATUS_DRAFT) {
                        throw new DomainException('INVOICE_NOT_DRAFT');
                    }

                    if ($hasInvoiceDate) {
                        $locked->invoice_date = $invoiceDate;
                    }
                    if ($hasTaxNumber) {
                        $locked->tax_invoice_number = $taxInvoiceNumber;
                    }
                    if ($hasTaxDate) {
                        $locked->tax_invoice_date = $taxInvoiceDate;
                    }
                    if ($hasNotes) {
                        $locked->notes = $notes;
                    }
                    $locked->save();

                    return $locked;
                });
            },
        );
    }

    /**
     * Batalkan Draft termin: status `Cancelled` dengan tepat satu
     * audit manual event `cancelled` (observer generik ditekan).
     * Invoice Cancelled tidak mengikat kumulatif termin.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | INVOICE_NOT_DRAFT
     * @throws ModelNotFoundException Bila invoice/proyek tidak ada atau terarsip
     */
    public function cancelDraft(int $invoiceId, User $actor): Invoice
    {
        $invoice = $this->findInvoice($invoiceId);
        $project = $this->findProject((int) $invoice->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $invoice->company_id,
            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            $actorId,
            function () use ($invoiceId, $actor, $actorId): Invoice {
                return DB::transaction(function () use ($invoiceId, $actor, $actorId): Invoice {
                    $locked = $this->lockInvoiceForWrite($invoiceId, $actor);

                    if ($locked->status !== Invoice::STATUS_DRAFT) {
                        throw new DomainException('INVOICE_NOT_DRAFT');
                    }

                    $beforeStatus = (string) $locked->status;
                    $locked->status = Invoice::STATUS_CANCELLED;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'cancelled', ['status' => $beforeStatus], [
                        'status' => Invoice::STATUS_CANCELLED,
                    ], $actorId);

                    return $locked->fresh() ?? $locked;
                });
            },
        );
    }

    /**
     * Tempelkan berkas gate baru (`signed_minutes` atau
     * `invoice_document`) pada invoice: storeFile kanonis ->
     * attach (nomor register memakai kode proyek) -> submit
     * lampiran, seluruhnya dalam runWith(scope invoice, aktor).
     * Sesudah lampiran Submitted, `transitionToPaidIfSettled`
     * dipanggil (Task 4): melengkapi BA/berkas terakhir pada
     * invoice yang kumulatif diterimanya sudah lunas memicu
     * transisi Paid yang tertunda — tanpa efek (false) pada
     * status bukan Approved, kumulatif kurang, atau gate lain
     * belum lengkap. Mengembalikan lampiran berstatus
     * Submitted (gate-usable).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | INVOICE_NOT_ATTACHABLE | ATTACHMENT_FILE_STORE_FAILED
     * @throws ModelNotFoundException Bila invoice/proyek tidak ada atau terarsip
     * @throws ValidationException field type Bila tipe di luar dua nilai gate
     */
    public function attachBerkas(int $invoiceId, string $type, UploadedFile $file, User $actor, ?string $issuer = null): DocumentAttachment
    {
        $invoice = $this->findInvoice($invoiceId);
        $project = $this->findProject((int) $invoice->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if (! in_array($invoice->status, self::ATTACHABLE_STATUSES, true)) {
            throw new DomainException('INVOICE_NOT_ATTACHABLE');
        }

        $type = trim($type);
        if (! in_array($type, ['signed_minutes', 'invoice_document'], true)) {
            throw ValidationException::withMessages([
                'type' => ['Jenis berkas termin harus signed_minutes atau invoice_document.'],
            ]);
        }

        $companyId = (int) $invoice->company_id;
        $branchId = $invoice->branch_id !== null ? (int) $invoice->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $normalizedIssuer = $issuer !== null && trim($issuer) !== '' ? trim($issuer) : null;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($invoice, $file, $type, $actor, $actorId, $normalizedIssuer, $project, $branchId): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, (int) $invoice->company_id);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu sebelum exception diteruskan,
                // agar tidak ada objek yatim (pola attachCertificate).
                try {
                    $attachment = $this->attachmentService->attach(
                        Invoice::class,
                        (int) $invoice->id,
                        $type,
                        $filePath,
                        $actorId,
                        $normalizedIssuer,
                        (string) $project->code,
                        $branchId,
                        (int) $invoice->project_id,
                    );
                } catch (\Throwable $e) {
                    Storage::disk('s3')->delete($filePath);

                    throw $e;
                }

                $submitted = $this->attachmentService->submit((int) $attachment->id, $actorId);

                // Berkas terakhir yang melengkapi gerbang pada
                // invoice lunas memicu transisi Paid yang
                // tertunda; false tanpa efek bila status bukan
                // Approved / kumulatif kurang / gate lain belum
                // lengkap (exception scope/Closed tetap diteruskan).
                $this->transitionToPaidIfSettled((int) $invoice->id, $actor);

                return $submitted->fresh() ?? $submitted;
            },
        );
    }

    /**
     * Ubah info faktur pajak termin (data manual, bukan posting:
     * tanpa gerbang periode). `$data`: tax_invoice_number?,
     * tax_invoice_date? — kunci yang hadir ditulis (kosong
     * menjadi null), kunci absen tidak diubah.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | INVOICE_NOT_EDITABLE
     * @throws ModelNotFoundException Bila invoice/proyek tidak ada atau terarsip
     * @throws ValidationException field tax_invoice_date Bila tanggal tidak ketat Y-m-d
     */
    public function updateTaxInfo(int $invoiceId, array $data, User $actor): Invoice
    {
        $invoice = $this->findInvoice($invoiceId);
        $project = $this->findProject((int) $invoice->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if (! in_array($invoice->status, self::ATTACHABLE_STATUSES, true)) {
            throw new DomainException('INVOICE_NOT_EDITABLE');
        }

        $hasTaxNumber = array_key_exists('tax_invoice_number', $data);
        $taxInvoiceNumber = $hasTaxNumber ? $this->normalizeNullableText($data['tax_invoice_number'] ?? null) : null;
        $hasTaxDate = array_key_exists('tax_invoice_date', $data);
        $taxInvoiceDate = $hasTaxDate ? $this->resolveTaxInvoiceDate($data['tax_invoice_date'] ?? null) : null;

        return $this->companyContext->runWith(
            (int) $invoice->company_id,
            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($invoiceId, $actor, $hasTaxNumber, $taxInvoiceNumber, $hasTaxDate, $taxInvoiceDate): Invoice {
                return DB::transaction(function () use ($invoiceId, $actor, $hasTaxNumber, $taxInvoiceNumber, $hasTaxDate, $taxInvoiceDate): Invoice {
                    $locked = $this->lockInvoiceForWrite($invoiceId, $actor);

                    if (! in_array($locked->status, self::ATTACHABLE_STATUSES, true)) {
                        throw new DomainException('INVOICE_NOT_EDITABLE');
                    }

                    if ($hasTaxNumber) {
                        $locked->tax_invoice_number = $taxInvoiceNumber;
                    }
                    if ($hasTaxDate) {
                        $locked->tax_invoice_date = $taxInvoiceDate;
                    }
                    $locked->save();

                    return $locked;
                });
            },
        );
    }

    /**
     * Kumulatif diterima termin ini: Σ `allocation_amount` kas
     * berkategori `termin_receipt` tertaut invoice, bcadd 2dp
     * (`0.00` bila belum ada).
     */
    public function receivedAmount(int $invoiceId): string
    {
        $total = '0.00';
        $amounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('invoice_id', $invoiceId)
            ->where('category', FinancialTransaction::CATEGORY_TERMIN_RECEIPT)
            ->whereNotNull('allocation_amount')
            ->pluck('allocation_amount');

        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Sisa tagihan per mata uang invoice proyek: Σ (net_amount −
     * receivedAmount) invoice Approved saja, key terurut currency.
     *
     * @return array<string, string>
     */
    public function outstandingByCurrency(int $projectId): array
    {
        $totals = [];
        $invoices = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->where('status', Invoice::STATUS_APPROVED)
            ->orderBy('id')
            ->get();

        foreach ($invoices as $invoice) {
            $currency = strtoupper(trim((string) $invoice->currency_code));
            $remaining = bcsub(bcadd((string) $invoice->net_amount, '0', 2), $this->receivedAmount((int) $invoice->id), 2);
            $totals[$currency] = bcadd($totals[$currency] ?? '0.00', $remaining, 2);
        }

        ksort($totals);

        return $totals;
    }

    /**
     * Ajukan termin untuk approval subjek `invoice`. Urutan P-12
     * persis: (1) penjaga kumulatif/kontrak read-only terhadap
     * baris tersimpan mengecualikan invoice ini; (2) `ensureOpen`
     * tanggal invoice; (3) `resolveSteps('invoice', ...)`
     * read-only — rantai tak terkonfigurasi menolak SEBELUM nomor
     * terbakar; (4) bila `number` null, alokasi
     * `DocumentNumberService::next(..., 'invoice', at: invoice_date)`
     * dalam `runWith(scope proyek, aktor)` SEBELUM transaksi tulis
     * dibuka (nomor teralokasi yang gagal sesudahnya hangus
     * sebagai gap registry yang sah); (5) satu `DB::transaction`
     * dalam `runWith`: kunci proyek lalu invoice, periksa ulang
     * status/scope/Closed/opname/penjaga/`ensureOpen`, tulis
     * `Submitted` + `number` + `submitted_by`/`submitted_at` +
     * `rejection_reason` null dengan tepat satu audit manual
     * `submitted` (observer generik ditekan), lalu
     * `ApprovalService::submit(...)` dalam transaksi yang sama.
     * Invoice `Submitted` didelegasikan langsung ke
     * `ApprovalService::submit` (pola RabRevisionService::
     * submitForApproval; normalnya melempar
     * `APPROVAL_ALREADY_PENDING` dari guard existing).
     * Resubmit dari `Rejected` mempertahankan nomor yang sama.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | INVOICE_NOT_SUBMITTABLE | INVOICE_OPNAME_NOT_APPROVED | INVOICE_CONTRACT_REQUIRED | INVOICE_GROSS_EXCEEDS_ELIGIBLE | INVOICE_EXCEEDS_CONTRACT_VALUE | PERIOD_CLOSED | PERIOD_NOT_DEFINED | APPROVAL_CHAIN_NOT_CONFIGURED | APPROVAL_ALREADY_PENDING
     * @throws ModelNotFoundException Bila invoice/proyek/opname tidak ada atau terarsip
     */
    public function submitForApproval(int $invoiceId, User $actor): ApprovalRequest
    {
        $invoice = $this->findInvoice($invoiceId);
        $project = $this->findProject((int) $invoice->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if (in_array($invoice->status, [Invoice::STATUS_APPROVED, Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED], true)) {
            throw new DomainException('INVOICE_NOT_SUBMITTABLE');
        }

        $actorId = (int) $actor->getAuthIdentifier();

        if ($invoice->status === Invoice::STATUS_SUBMITTED) {
            return $this->approvalService->submit(Invoice::class, $invoiceId, 'invoice', $actorId);
        }

        $this->assertTriggerOpnameApproved($invoice);

        // (1) Penjaga read-only terhadap baris tersimpan,
        // mengecualikan invoice ini, sebelum gerbang apa pun.
        $this->assertStoredLinesWithinGuards($invoice);

        $companyId = (int) $invoice->company_id;
        $branchId = $invoice->branch_id !== null ? (int) $invoice->branch_id : null;
        $invoiceDateAt = $this->invoiceDateAt($invoice);

        // (2) Periode tanggal invoice wajib Open.
        $this->periodLockService->ensureOpen($companyId, $branchId, (int) $invoice->project_id, $invoiceDateAt);

        // (3) Rantai approval wajib terkonfigurasi sebelum nomor
        // dialokasikan: penolakan di sini tidak membakar nomor.
        $this->approvalConfigService->resolveSteps('invoice', $companyId, $branchId);

        // (4) Alokasi nomor P-12 sebelum transaksi tulis dibuka;
        // nomor yang sudah ada (resubmit Rejected) dipertahankan.
        $number = $invoice->number !== null && trim((string) $invoice->number) !== ''
            ? (string) $invoice->number
            : $this->companyContext->runWith(
                $companyId,
                $branchId,
                $actorId,
                fn (): string => $this->documentNumberService->next(
                    $companyId,
                    $branchId,
                    (string) $project->code,
                    'invoice',
                    at: $invoiceDateAt,
                ),
            );

        // (5) Satu transaksi tulis: kunci proyek lalu invoice,
        // periksa ulang semuanya pada angka terkunci, tulis
        // status, lalu ApprovalService::submit bergabung ke
        // transaksi yang sama.
        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($invoiceId, $actor, $actorId, $number): ApprovalRequest {
                return DB::transaction(function () use ($invoiceId, $actor, $actorId, $number): ApprovalRequest {
                    $locked = $this->lockInvoiceForWrite($invoiceId, $actor);

                    if ($locked->status === Invoice::STATUS_SUBMITTED) {
                        return $this->approvalService->submit(Invoice::class, $invoiceId, 'invoice', $actorId);
                    }

                    if (! in_array($locked->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_REJECTED], true)) {
                        throw new DomainException('INVOICE_NOT_SUBMITTABLE');
                    }

                    $this->assertTriggerOpnameApproved($locked);
                    $this->assertStoredLinesWithinGuards($locked);
                    $this->periodLockService->ensureOpen(
                        (int) $locked->company_id,
                        $locked->branch_id !== null ? (int) $locked->branch_id : null,
                        (int) $locked->project_id,
                        $this->invoiceDateAt($locked),
                    );

                    $beforeStatus = (string) $locked->status;
                    $submittedAt = now();
                    $locked->status = Invoice::STATUS_SUBMITTED;
                    $locked->number = $number;
                    $locked->submitted_by = $actorId;
                    $locked->submitted_at = $submittedAt;
                    $locked->rejection_reason = null;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'submitted', ['status' => $beforeStatus], [
                        'status' => Invoice::STATUS_SUBMITTED,
                        'number' => $number,
                        'submitted_by' => $actorId,
                        'submitted_at' => $submittedAt->format('Y-m-d H:i:s'),
                    ], $actorId);

                    return $this->approvalService->submit(Invoice::class, $invoiceId, 'invoice', $actorId);
                });
            },
        );
    }

    /**
     * Finalisasi approval: invoice Submitted -> Approved dengan
     * tepat satu audit manual `approved` (observer generik
     * ditekan). Hanya dipanggil handler `invoice` dari dalam
     * transaksi keputusan ApprovalService (otorisasi aktor —
     * maker != checker, scope strict, peran snapshot — tetap
     * milik ApprovalService). Proyek dikunci lebih dulu lalu
     * invoice; kegagalan pemeriksaan ulang mana pun membatalkan
     * keputusan approval utuh (rollback transaksi luar).
     * Approval TIDAK pernah menunggu berkas — gerbang §7.3 hanya
     * untuk transisi ke Paid.
     *
     * @throws DomainException INVOICE_NOT_SUBMITTED | PROJECT_CLOSED | INVOICE_OPNAME_NOT_APPROVED | INVOICE_CONTRACT_REQUIRED | INVOICE_GROSS_EXCEEDS_ELIGIBLE | INVOICE_EXCEEDS_CONTRACT_VALUE | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila invoice/proyek/opname tidak ada atau terarsip
     */
    public function markApprovedByApproval(ApprovalRequest $request, int $actorId): void
    {
        $invoice = $this->findInvoice((int) $request->subject_id);
        $projectId = (int) $invoice->project_id;

        $this->companyContext->runWith(
            (int) $invoice->company_id,
            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            $actorId,
            function () use ($request, $actorId, $projectId): void {
                DB::transaction(function () use ($request, $actorId, $projectId): void {
                    $invoiceId = (int) $request->subject_id;
                    $lockedProject = $this->lockProject($projectId);

                    /** @var Invoice $locked */
                    $locked = Invoice::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->findOrFail($invoiceId);

                    if ($locked->status !== Invoice::STATUS_SUBMITTED) {
                        throw new DomainException('INVOICE_NOT_SUBMITTED');
                    }

                    $this->assertProjectNotClosed($lockedProject);
                    $this->assertTriggerOpnameApproved($locked);
                    $this->assertStoredLinesWithinGuards($locked);
                    $this->periodLockService->ensureOpen(
                        (int) $lockedProject->company_id,
                        $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        (int) $lockedProject->id,
                        $this->invoiceDateAt($locked),
                    );

                    $beforeStatus = (string) $locked->status;
                    $approvedAt = now();
                    $locked->status = Invoice::STATUS_APPROVED;
                    $locked->approved_by = $actorId;
                    $locked->approved_at = $approvedAt;
                    $locked->rejection_reason = null;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'approved', ['status' => $beforeStatus], [
                        'status' => Invoice::STATUS_APPROVED,
                        'approved_by' => $actorId,
                        'approved_at' => $approvedAt->format('Y-m-d H:i:s'),
                    ], $actorId);
                });
            },
        );
    }

    /**
     * Finalisasi penolakan: invoice Submitted -> Rejected dengan
     * `rejection_reason` terisi dan nomor dipertahankan (resubmit
     * tidak mengalokasi nomor baru), tepat satu audit manual
     * `rejected` (observer generik ditekan). Hanya dipanggil
     * handler `invoice` dari dalam transaksi keputusan
     * ApprovalService.
     *
     * @throws DomainException INVOICE_NOT_SUBMITTED
     * @throws ModelNotFoundException Bila invoice tidak ada atau terarsip
     * @throws ValidationException field rejection_reason Bila alasan kosong (backstop; ApprovalService::reject sudah menolak)
     */
    public function markRejectedByApproval(ApprovalRequest $request, int $actorId, string $reason): void
    {
        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $invoice = $this->findInvoice((int) $request->subject_id);
        $projectId = (int) $invoice->project_id;

        $this->companyContext->runWith(
            (int) $invoice->company_id,
            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            $actorId,
            function () use ($request, $actorId, $projectId, $trimmedReason): void {
                DB::transaction(function () use ($request, $actorId, $projectId, $trimmedReason): void {
                    $invoiceId = (int) $request->subject_id;
                    $this->lockProject($projectId);

                    /** @var Invoice $locked */
                    $locked = Invoice::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->findOrFail($invoiceId);

                    if ($locked->status !== Invoice::STATUS_SUBMITTED) {
                        throw new DomainException('INVOICE_NOT_SUBMITTED');
                    }

                    $beforeStatus = (string) $locked->status;
                    $locked->status = Invoice::STATUS_REJECTED;
                    $locked->rejection_reason = $trimmedReason;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'rejected', ['status' => $beforeStatus], [
                        'status' => Invoice::STATUS_REJECTED,
                        'rejection_reason' => $trimmedReason,
                    ], $actorId);
                });
            },
        );
    }

    /**
     * Gerbang Paid §7.3 berurutan: opname pemicu wajib tetap
     * Approved (`INVOICE_OPNAME_NOT_APPROVED`), BA opname
     * `signed_minutes` gate-usable pada invoice wajib ada
     * (`INVOICE_BA_REQUIRED`), berkas `invoice_document`
     * gate-usable pada invoice wajib ada
     * (`INVOICE_DOCUMENT_REQUIRED`). Pemeriksaan gerbang ini
     * hanya pada transisi ke Paid, bukan pada submit/approve.
     * Tidak memeriksa status invoice/kumulatif (milik
     * `transitionToPaidIfSettled`).
     *
     * @throws DomainException INVOICE_OPNAME_NOT_APPROVED | INVOICE_BA_REQUIRED | INVOICE_DOCUMENT_REQUIRED
     */
    public function assertPaidGateSatisfied(Invoice $invoice): void
    {
        $opname = OpnamePeriod::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($invoice->opname_period_id);

        if ($opname === null
            || (int) $opname->project_id !== (int) $invoice->project_id
            || $opname->status !== OpnamePeriod::STATUS_APPROVED) {
            throw new DomainException('INVOICE_OPNAME_NOT_APPROVED');
        }

        if (! $this->attachmentService->usableForGate(Invoice::class, (int) $invoice->id, 'signed_minutes')) {
            throw new DomainException('INVOICE_BA_REQUIRED');
        }

        if (! $this->attachmentService->usableForGate(Invoice::class, (int) $invoice->id, 'invoice_document')) {
            throw new DomainException('INVOICE_DOCUMENT_REQUIRED');
        }
    }

    /**
     * Transisi Approved -> Paid bila kumulatif diterima sudah
     * melunasi `net_amount` DAN gerbang berkas §7.3 lengkap.
     * Satu transaksi terkunci (proyek lalu invoice; scope strict
     * + proyek tidak Closed ditegakkan `lockInvoiceForWrite` dan
     * exception-nya diteruskan). Mengembalikan `false` TANPA
     * tulis dan tanpa exception bila status bukan Approved
     * (termasuk Paid terminal), kumulatif diterima masih di
     * bawah net, atau salah satu kode gerbang §7.3 gagal —
     * pemanggil kas/berkas (Task 4) tidak boleh gagal hanya
     * karena gate belum lengkap. Kegagalan lain (scope, Closed,
     * DB) tetap exception. Efek bila lolos: `Paid` + tepat satu
     * audit manual `paid` (observer generik ditekan), return
     * `true`. Method ini tidak menulis kas dan tidak memeriksa
     * `ensureOpen` (tanggal posting kasnya sudah diperiksa
     * pemanggil kas; transisi status bukan posting baru).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED
     * @throws ModelNotFoundException Bila invoice/proyek tidak ada atau terarsip
     */
    public function transitionToPaidIfSettled(int $invoiceId, User $actor): bool
    {
        $invoice = $this->findInvoice($invoiceId);
        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $invoice->company_id,
            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            $actorId,
            function () use ($invoiceId, $actor, $actorId): bool {
                return DB::transaction(function () use ($invoiceId, $actor, $actorId): bool {
                    $locked = $this->lockInvoiceForWrite($invoiceId, $actor);

                    if ($locked->status !== Invoice::STATUS_APPROVED) {
                        return false;
                    }

                    $received = $this->receivedAmount($invoiceId);
                    $net = bcadd((string) $locked->net_amount, '0', 2);

                    if (bccomp($received, $net, 2) < 0) {
                        return false;
                    }

                    try {
                        $this->assertPaidGateSatisfied($locked);
                    } catch (DomainException $e) {
                        if (in_array($e->getMessage(), ['INVOICE_OPNAME_NOT_APPROVED', 'INVOICE_BA_REQUIRED', 'INVOICE_DOCUMENT_REQUIRED'], true)) {
                            return false;
                        }

                        throw $e;
                    }

                    $beforeStatus = (string) $locked->status;
                    $locked->status = Invoice::STATUS_PAID;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'paid', ['status' => $beforeStatus], [
                        'status' => Invoice::STATUS_PAID,
                    ], $actorId);

                    return true;
                });
            },
        );
    }

    /**
     * Hitung baris kandidat termin dari angka terkunci (wajib
     * dipanggil di dalam DB::transaction penulis dengan proyek
     * sudah terkunci): untuk tiap RabItem yang punya progres
     * Approved ber-`period_end` ≤ pemicu, cumulative_volume
     * dihitung ulang dari Σ period_volume, prior_gross dari
     * termin mengikat ber-`period_end` < pemicu, gross =
     * cumulative_amount − prior_gross. Baris gross nol tidak
     * ditulis; gross negatif dan penjaga anti-dobel lintas
     * pemicu menolak sebelum tulis apa pun.
     *
     * @return array{lines: list<array<string, string|int>>, total_gross: string, total_retention: string, total_net: string}
     *
     * @throws DomainException INVOICE_NO_ELIGIBLE_PROGRESS | INVOICE_GROSS_EXCEEDS_ELIGIBLE
     */
    private function computeCandidateLines(int $projectId, string $triggerPeriodEnd, string $retentionPercentSnapshot): array
    {
        $eligibleVolumes = $this->eligibleVolumesAt($projectId, $triggerPeriodEnd);

        if ($eligibleVolumes === []) {
            throw new DomainException('INVOICE_NO_ELIGIBLE_PROGRESS');
        }

        ksort($eligibleVolumes);
        $retentionFactor = bcdiv($retentionPercentSnapshot, '100', 6);
        $lines = [];
        $totalGross = '0.00';
        $totalRetention = '0.00';
        $totalNet = '0.00';

        foreach ($eligibleVolumes as $itemId => $cumulativeVolume) {
            // Ruling Task 3: item terarsip dengan progres Approved
            // historis tetap tertagih — tanpa filter deleted_at di
            // sini; filter project_id dan penjaga lain dipertahankan.
            // Anti-arsip hanya berlaku untuk penugasan BARU.
            $item = RabItem::query()
                ->withoutGlobalScopes()
                ->where('project_id', $projectId)
                ->find($itemId);

            if ($item === null) {
                continue;
            }

            $unitPrice = bcadd((string) $item->unit_price, '0', 2);
            $cumulativeAmount = bcmul($cumulativeVolume, $unitPrice, 2);
            $priorGross = $this->bindingGrossForItem($projectId, $itemId, $triggerPeriodEnd, strictBefore: true);
            $gross = bcsub($cumulativeAmount, $priorGross, 2);

            if (bccomp($gross, '0', 2) < 0) {
                throw new DomainException('INVOICE_GROSS_EXCEEDS_ELIGIBLE');
            }

            if (bccomp($gross, '0', 2) === 0) {
                continue;
            }

            // Penjaga anti-dobel lintas urutan: gross mengikat
            // SEMUA pemicu (termasuk yang period_end-nya sesudah
            // pemicu ini) + kandidat ≤ kumulatif Approved terbaru.
            $bindingAll = $this->bindingGrossForItem($projectId, $itemId, null, strictBefore: false);
            $latestEligibleAmount = $this->latestEligibleAmount($projectId, $itemId, $unitPrice);
            if (bccomp(bcadd($bindingAll, $gross, 2), $latestEligibleAmount, 2) > 0) {
                throw new DomainException('INVOICE_GROSS_EXCEEDS_ELIGIBLE');
            }

            $retention = bcmul($gross, $retentionFactor, 2);
            $net = bcsub($gross, $retention, 2);

            $lines[] = [
                'rab_item_id' => $itemId,
                'cumulative_volume' => bcadd($cumulativeVolume, '0', 4),
                'unit_price' => $unitPrice,
                'cumulative_amount' => $cumulativeAmount,
                'prior_gross_amount' => bcadd($priorGross, '0', 2),
                'gross_amount' => $gross,
                'retention_amount' => $retention,
                'net_amount' => $net,
            ];
            $totalGross = bcadd($totalGross, $gross, 2);
            $totalRetention = bcadd($totalRetention, $retention, 2);
            $totalNet = bcadd($totalNet, $net, 2);
        }

        if ($lines === []) {
            throw new DomainException('INVOICE_NO_ELIGIBLE_PROGRESS');
        }

        return [
            'lines' => $lines,
            'total_gross' => bcadd($totalGross, '0', 2),
            'total_retention' => bcadd($totalRetention, '0', 2),
            'total_net' => bcadd($totalNet, '0', 2),
        ];
    }

    /**
     * Σ `period_volume` entry Approved per RabItem yang opname
     * periodenya ber-`period_end` ≤ pemicu, bcadd skala 4
     * (hitung ulang; kolom snapshot `cumulative_volume` entry
     * tidak dibaca).
     *
     * @return array<int, string>
     */
    private function eligibleVolumesAt(int $projectId, string $triggerPeriodEnd): array
    {
        $entries = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('progress_entries.deleted_at')
            ->join('opname_periods', 'opname_periods.id', '=', 'progress_entries.opname_period_id')
            ->whereNull('opname_periods.deleted_at')
            ->where('opname_periods.project_id', $projectId)
            ->where('progress_entries.project_id', $projectId)
            ->whereDate('opname_periods.period_end', '<=', $triggerPeriodEnd)
            ->where('progress_entries.status', ProgressEntry::STATUS_APPROVED)
            ->get(['progress_entries.rab_item_id', 'progress_entries.period_volume']);

        $totals = [];
        foreach ($entries as $entry) {
            $itemId = (int) $entry->rab_item_id;
            $totals[$itemId] = bcadd($totals[$itemId] ?? '0.0000', bcadd((string) $entry->period_volume, '0', 4), 4);
        }

        return $totals;
    }

    /**
     * Nilai kumulatif Approved terbaru satu item: Σ
     * `period_volume` Approved seluruhnya × harga snapshot item.
     */
    private function latestEligibleAmount(int $projectId, int $itemId, string $unitPrice): string
    {
        $entries = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('progress_entries.deleted_at')
            ->join('opname_periods', 'opname_periods.id', '=', 'progress_entries.opname_period_id')
            ->whereNull('opname_periods.deleted_at')
            ->where('opname_periods.project_id', $projectId)
            ->where('progress_entries.project_id', $projectId)
            ->where('progress_entries.rab_item_id', $itemId)
            ->where('progress_entries.status', ProgressEntry::STATUS_APPROVED)
            ->pluck('progress_entries.period_volume');

        $totalVolume = '0.0000';
        foreach ($entries as $volume) {
            $totalVolume = bcadd($totalVolume, bcadd((string) $volume, '0', 4), 4);
        }

        return bcmul($totalVolume, $unitPrice, 2);
    }

    /**
     * Σ gross_amount baris termin mengikat satu item proyek.
     * Bila $triggerPeriodEnd terisi dan $strictBefore, hanya
     * pemicu ber-`period_end` < pemicu yang dihitung (definisi
     * prior_gross); tanpa tanggal, semua pemicu dihitung
     * (penjaga anti-dobel).
     */
    private function bindingGrossForItem(int $projectId, int $itemId, ?string $triggerPeriodEnd, bool $strictBefore, ?int $excludeInvoiceId = null): string
    {
        $query = InvoiceLine::query()
            ->withoutGlobalScopes()
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereNull('invoices.deleted_at')
            ->where('invoices.project_id', $projectId)
            ->whereIn('invoices.status', Invoice::BINDING_STATUSES)
            ->where('invoice_lines.rab_item_id', $itemId);

        if ($excludeInvoiceId !== null) {
            $query->where('invoice_lines.invoice_id', '!=', $excludeInvoiceId);
        }

        if ($triggerPeriodEnd !== null && $strictBefore) {
            $query->join('opname_periods', 'opname_periods.id', '=', 'invoices.opname_period_id')
                ->whereNull('opname_periods.deleted_at')
                ->whereDate('opname_periods.period_end', '<', $triggerPeriodEnd);
        }

        $total = '0.00';
        foreach ($query->pluck('invoice_lines.gross_amount') as $gross) {
            $total = bcadd($total, bcadd((string) $gross, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Σ gross_amount header termin mengikat seluruh proyek.
     */
    private function bindingHeaderGross(int $projectId, ?int $excludeInvoiceId = null): string
    {
        $total = '0.00';
        $query = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->whereIn('status', Invoice::BINDING_STATUSES);

        if ($excludeInvoiceId !== null) {
            $query->whereKeyNot($excludeInvoiceId);
        }

        $values = $query->pluck('gross_amount');

        foreach ($values as $value) {
            $total = bcadd($total, bcadd((string) $value, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Parse ketat Y-m-d pola ScheduleService::parseDate:
     * createFromFormat '!Y-m-d' + round-trip; tanggal kalender
     * tidak nyata ditolak, bukan rollover.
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
     * Tanggal faktur pajak opsional: kosong menjadi null; terisi
     * wajib ketat Y-m-d.
     *
     * @throws ValidationException field tax_invoice_date
     */
    private function resolveTaxInvoiceDate(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return $this->parseDate($value, 'tax_invoice_date');
    }

    private function findOpname(mixed $value): OpnamePeriod
    {
        $opnameId = $this->positiveId($value);

        if ($opnameId === null) {
            throw new ModelNotFoundException;
        }

        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak opname terarsip (ModelNotFound).
        return OpnamePeriod::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($opnameId);
    }

    private function findInvoice(int $invoiceId): Invoice
    {
        return Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($invoiceId);
    }

    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * Kontrak hidup proyek tanpa trashed; null bila proyek belum
     * punya kontrak (atau kontraknya terarsip).
     */
    private function findContractForProject(int $projectId): ?Contract
    {
        return Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->first();
    }

    /**
     * Ambil invoice terkunci untuk penulis termin beserta
     * pemeriksaan ulang scope strict + proyek bukan Closed pada
     * angka terkunci; mengunci baris proyek paling pertama
     * (pola mutator Finance lain). Wajib dipanggil di dalam
     * DB::transaction; status spesifik jalur diperiksa pemanggil.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED
     */
    private function lockInvoiceForWrite(int $invoiceId, User $actor): Invoice
    {
        $invoice = $this->findInvoice($invoiceId);
        $lockedProject = $this->lockProject((int) $invoice->project_id);
        $this->assertWithinStrictScope($actor, $lockedProject);
        $this->assertProjectNotClosed($lockedProject);

        /** @var Invoice */
        return Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($invoiceId);
    }

    /**
     * Ambil proyek terkunci untuk penulis termin (pola
     * FinancialTransactionService::lockProject). Wajib dipanggil
     * di dalam DB::transaction.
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
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek termin.');
        }
    }

    private function periodEndString(OpnamePeriod $opname): string
    {
        $periodEnd = $opname->period_end;

        return $periodEnd instanceof DateTimeInterface
            ? $periodEnd->format('Y-m-d')
            : trim((string) $periodEnd);
    }

    /**
     * Opname pemicu invoice wajib tetap Approved (dan
     * se-proyek) pada pemeriksaan ulang submit/finalisasi.
     *
     * @throws DomainException INVOICE_OPNAME_NOT_APPROVED
     * @throws ModelNotFoundException Bila opname terarsip/tidak ada
     */
    private function assertTriggerOpnameApproved(Invoice $invoice): void
    {
        $opname = $this->findOpname($invoice->opname_period_id);

        if ((int) $opname->project_id !== (int) $invoice->project_id
            || $opname->status !== OpnamePeriod::STATUS_APPROVED) {
            throw new DomainException('INVOICE_OPNAME_NOT_APPROVED');
        }
    }

    /**
     * Penjaga kumulatif/kontrak terhadap baris TERSIMPAN invoice
     * ini, mengecualikan invoice itu sendiri dari himpunan
     * mengikat: per item Σ gross mengikat semua pemicu + gross
     * tersimpan <= kumulatif Approved terbaru item (harga
     * snapshot baris), dan Σ gross header mengikat + gross
     * tersimpan <= `Contract::currentValue()` hidup (AMENDMENT
     * Approved sesudah Draft menurunkan nilai kini). Dipakai
     * read-only pra-alokasi dan di dalam transaksi terkunci.
     *
     * @throws DomainException INVOICE_CONTRACT_REQUIRED | INVOICE_GROSS_EXCEEDS_ELIGIBLE | INVOICE_EXCEEDS_CONTRACT_VALUE
     */
    private function assertStoredLinesWithinGuards(Invoice $invoice): void
    {
        $projectId = (int) $invoice->project_id;
        $invoiceId = (int) $invoice->id;

        $contract = $this->findContractForProject($projectId);

        if ($contract === null) {
            throw new DomainException('INVOICE_CONTRACT_REQUIRED');
        }

        $lines = InvoiceLine::query()
            ->withoutGlobalScopes()
            ->where('invoice_id', $invoiceId)
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $itemId = (int) $line->rab_item_id;
            $unitPrice = bcadd((string) $line->unit_price, '0', 2);
            $bindingExcludingSelf = $this->bindingGrossForItem($projectId, $itemId, null, false, $invoiceId);
            $latestEligibleAmount = $this->latestEligibleAmount($projectId, $itemId, $unitPrice);

            if (bccomp(bcadd($bindingExcludingSelf, bcadd((string) $line->gross_amount, '0', 2), 2), $latestEligibleAmount, 2) > 0) {
                throw new DomainException('INVOICE_GROSS_EXCEEDS_ELIGIBLE');
            }
        }

        $bindingHeaderExcludingSelf = $this->bindingHeaderGross($projectId, $invoiceId);

        if (bccomp(bcadd($bindingHeaderExcludingSelf, bcadd((string) $invoice->gross_amount, '0', 2), 2), $contract->currentValue(), 2) > 0) {
            throw new DomainException('INVOICE_EXCEEDS_CONTRACT_VALUE');
        }
    }

    /**
     * Tanggal invoice sebagai DateTimeImmutable untuk
     * `ensureOpen`/`next(at:)` (cast `date` pada model).
     */
    private function invoiceDateAt(Invoice $invoice): DateTimeImmutable
    {
        $date = $invoice->invoice_date;
        $string = $date instanceof DateTimeInterface
            ? $date->format('Y-m-d')
            : trim((string) $date);

        return new DateTimeImmutable($string);
    }

    /**
     * Tulis satu baris audit domain yang ter-scope
     * company/branch invoice dengan aktor eksplisit, dalam
     * runWith scope invoice (pola MaterialApprovalService::
     * writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(Invoice $invoice, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $invoice->company_id,
            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            $actorId,
            function () use ($invoice, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    Invoice::class,
                    (int) $invoice->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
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
     * Id positif dari nilai mixed (int, float integral, atau
     * string numerik polos); selain itu null. String eksponen
     * ditolak regex pola existing.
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
}
