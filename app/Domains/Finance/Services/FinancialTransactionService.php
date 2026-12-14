<?php

namespace App\Domains\Finance\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Services\ProjectHandoverService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis ledger kas `financial_transactions`
 * (fondasi Tahap 7, Task 1): kas manual direct/overhead/other
 * lahir lewat `createManual()` di sini; penerimaan termin
 * lahir lewat `receiveInvoicePayment()` (Task 4); pembayaran
 * hutang lahir lewat `payPayable()` (Task 5); pembayaran upah
 * lahir lewat `payPayroll()` (Task 6); pelepasan retensi
 * lahir lewat `releaseRetention()` (Task 7); helper privat
 * yang lahir di task ini dipakai ulang method-method itu.
 *
 * Urutan `createManual()` dikunci dua lapis fail-closed:
 * proyek dimuat tanpa global scope (`whereNull('deleted_at')`
 * menolak arsip), scope strict aktor terhadap proyek
 * (`AuthorizationException`), proyek tidak Closed
 * (`PROJECT_CLOSED`), kategori manual + arah turunannya,
 * tanggal parse ketat Y-m-d, nominal regex unsigned plan
 * `^\d+(\.\d+)?$` maksimal 2 desimal dan > 0 (eksponen
 * ditolak sebelum bcmath), mata uang (kosong = mata uang
 * proyek), usability RabItem/PO se-proyek tanpa trashed,
 * lalu snapshot kurs beku `snapshotRate` (sama mata uang =
 * `1.000000`; tak ada rate -> `EXCHANGE_RATE_NOT_FOUND`)
 * dan `ensureOpen` fail-fast sebelum tulis. Satu
 * `DB::transaction` dalam `runWith(scope proyek, aktor)`
 * mengunci baris proyek `lockForUpdate`, memeriksa ulang
 * scope strict + tidak Closed + `ensureOpen` pada angka
 * terkunci, lalu menulis satu baris kas (`recorded_by` =
 * aktor; audit generik observer `created`, tanpa audit
 * manual). Kegagalan mana pun tidak menyisakan baris.
 *
 * Ledger kas tidak bernomor dan tidak punya approval chain
 * pada task ini (gerbang approval hanya termin §5.3);
 * field sistem (`payable_id`/`invoice_id`/`payroll_entry_id`/
 * `contract_id`/`allocation_*`/`retention_stage`) pada
 * payload manual diabaikan — tidak pernah ditulis jalur ini.
 * Scope tulis strict, baca lenient di policy/resource.
 */
class FinancialTransactionService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CurrencyService $currencyService,
        private readonly PeriodLockService $periodLockService,
        private readonly CompanyContext $companyContext,
        private readonly InvoiceService $invoiceService,
        private readonly AuditLogger $auditLogger,
        private readonly ProjectHandoverService $projectHandoverService,
    ) {}

    /**
     * Catat satu kas manual (direct_cost/overhead/other_income/
     * other_expense). `$data`: project_id, transaction_date,
     * category, amount, currency_code?, rab_item_id?,
     * purchase_order_id?, counterparty_name?, reference?, notes?
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | EXCHANGE_RATE_NOT_FOUND | FINANCE_RAB_ITEM_NOT_USABLE | FINANCE_PURCHASE_ORDER_NOT_USABLE
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila category/transaction_date/amount/currency_code/rab_item_id tidak valid
     */
    public function createManual(array $data, User $actor): FinancialTransaction
    {
        $project = $this->findProjectForWrite($data['project_id'] ?? null);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $category = $this->resolveManualCategory($data['category'] ?? null);
        $direction = $category === FinancialTransaction::CATEGORY_OTHER_INCOME
            ? FinancialTransaction::DIRECTION_IN
            : FinancialTransaction::DIRECTION_OUT;
        $transactionDate = $this->parseDate($data['transaction_date'] ?? null, 'transaction_date');

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $projectId = (int) $project->id;
        $actorId = (int) $actor->getAuthIdentifier();
        $transactionDateAt = new DateTimeImmutable($transactionDate);

        $amount = $this->normalizeAmount($data['amount'] ?? null);
        $currencyCode = $this->resolveCurrencyCode(
            $data['currency_code'] ?? null,
            strtoupper(trim((string) $project->currency_code)),
        );
        $rabItemId = $this->resolveRabItemId($data['rab_item_id'] ?? null, $category, $project);
        $purchaseOrderId = $this->resolvePurchaseOrderId($data['purchase_order_id'] ?? null, $project);

        $projectCurrency = strtoupper(trim((string) $project->currency_code));
        $exchangeRate = $this->snapshotRateOrFail($currencyCode, $projectCurrency, $transactionDate, $companyId);
        $amountProjectCurrency = bcmul($amount, $exchangeRate, 2);

        // ensureOpen fail-fast sesudah snapshot, sebelum tulis apa pun.
        $this->periodLockService->ensureOpen($companyId, $branchId, $projectId, $transactionDateAt);

        $counterpartyName = $this->normalizeNullableText($data['counterparty_name'] ?? null);
        $reference = $this->normalizeNullableText($data['reference'] ?? null);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $direction, $category, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $rabItemId, $purchaseOrderId, $counterpartyName, $reference, $notes, $actor, $actorId): FinancialTransaction {
                return DB::transaction(function () use ($projectId, $direction, $category, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $rabItemId, $purchaseOrderId, $counterpartyName, $reference, $notes, $actor, $actorId): FinancialTransaction {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->periodLockService->ensureOpen(
                        (int) $lockedProject->company_id,
                        $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        $projectId,
                        new DateTimeImmutable($transactionDate),
                    );

                    return FinancialTransaction::create([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'direction' => $direction,
                        'category' => $category,
                        'transaction_date' => $transactionDate,
                        'amount' => $amount,
                        'currency_code' => $currencyCode,
                        'exchange_rate_to_project' => $exchangeRate,
                        'amount_project_currency' => $amountProjectCurrency,
                        'allocation_amount' => null,
                        'allocation_currency_code' => null,
                        'rab_item_id' => $rabItemId,
                        'purchase_order_id' => $purchaseOrderId,
                        'payable_id' => null,
                        'invoice_id' => null,
                        'payroll_entry_id' => null,
                        'contract_id' => null,
                        'retention_stage' => null,
                        'counterparty_name' => $counterpartyName,
                        'reference' => $reference,
                        'notes' => $notes,
                        'recorded_by' => $actorId,
                    ]);
                });
            },
        );
    }

    /**
     * Catat penerimaan termin: kas masuk `termin_receipt`
     * teralokasi ke satu invoice Approved (Task 4). `$data`:
     * invoice_id, transaction_date, amount, currency_code?,
     * reference?, notes? — field transfer
     * (`category`/`direction`/`allocation_*`/`rab_item_id`/
     * `payable_id`/`payroll_entry_id`/`contract_id`) pada
     * `$data` diabaikan; service menurunkan
     * category=`termin_receipt`, direction=`in`, invoice_id,
     * dan project_id invoice.
     *
     * Urutan pola Task 1: invoice dimuat tanpa trashed
     * (`ModelNotFoundException`), scope strict aktor terhadap
     * proyek invoice, proyek tidak Closed, status wajib
     * Approved (`INVOICE_NOT_PAYABLE` untuk
     * Draft/Submitted/Rejected/Paid/Cancelled — penerimaan
     * sesudah Paid tidak pernah tercatat), tanggal parse
     * ketat, nominal regex unsigned > 0 maksimal 2dp, mata
     * uang (kosong = mata uang invoice), snapshot kurs
     * transaksi ke proyek, konversi target ke mata uang
     * invoice (`allocation_amount`; sama mata uang =
     * nominal apa adanya, selain itu bcmul snapshotRate
     * tanpa toleransi), lalu `ensureOpen` fail-fast. Satu
     * `DB::transaction` dalam `runWith(scope proyek, aktor)`
     * mengunci proyek lalu invoice, memeriksa ulang
     * scope/Closed/`ensureOpen`/status Approved, menolak
     * kumulatif existing + alokasi baru > `net_amount`
     * (`FINANCE_ALLOCATION_EXCEEDS_REMAINING`) sebelum tulis
     * apa pun, menulis satu baris kas (audit generik
     * `created`), lalu memanggil
     * `InvoiceService::transitionToPaidIfSettled` dalam
     * transaksi yang sama — invoice menjadi Paid hanya bila
     * kumulatif ≥ net DAN gerbang berkas §7.3 lolos; bila
     * berkas belum lengkap tulisan kas tetap ter-commit dan
     * invoice tetap Approved tanpa exception (ruling P3).
     * Penerimaan parsial didukung: status invoice tetap
     * Approved sampai Paid.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek invoice
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | EXCHANGE_RATE_NOT_FOUND | INVOICE_NOT_PAYABLE | FINANCE_ALLOCATION_EXCEEDS_REMAINING
     * @throws ModelNotFoundException Bila invoice/proyek tidak ada atau terarsip
     * @throws ValidationException Bila transaction_date/amount/currency_code tidak valid
     */
    public function receiveInvoicePayment(array $data, User $actor): FinancialTransaction
    {
        $invoice = $this->findInvoiceForReceipt($data['invoice_id'] ?? null);
        $project = $this->findProject((int) $invoice->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if ($invoice->status !== Invoice::STATUS_APPROVED) {
            throw new DomainException('INVOICE_NOT_PAYABLE');
        }

        $transactionDate = $this->parseDate($data['transaction_date'] ?? null, 'transaction_date');

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $projectId = (int) $project->id;
        $invoiceId = (int) $invoice->id;
        $actorId = (int) $actor->getAuthIdentifier();
        $transactionDateAt = new DateTimeImmutable($transactionDate);

        $amount = $this->normalizeAmount($data['amount'] ?? null);
        $invoiceCurrency = strtoupper(trim((string) $invoice->currency_code));
        $currencyCode = $this->resolveCurrencyCode($data['currency_code'] ?? null, $invoiceCurrency);

        $projectCurrency = strtoupper(trim((string) $project->currency_code));
        $exchangeRate = $this->snapshotRateOrFail($currencyCode, $projectCurrency, $transactionDate, $companyId);
        $amountProjectCurrency = bcmul($amount, $exchangeRate, 2);
        $allocationAmount = $currencyCode === $invoiceCurrency
            ? $amount
            : $this->convertAmount($amount, $currencyCode, $invoiceCurrency, $transactionDate, $companyId);

        // ensureOpen fail-fast sesudah snapshot, sebelum tulis apa pun.
        $this->periodLockService->ensureOpen($companyId, $branchId, $projectId, $transactionDateAt);

        $reference = $this->normalizeNullableText($data['reference'] ?? null);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $invoiceId, $invoiceCurrency, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $allocationAmount, $reference, $notes, $actor, $actorId): FinancialTransaction {
                return DB::transaction(function () use ($projectId, $invoiceId, $invoiceCurrency, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $allocationAmount, $reference, $notes, $actor, $actorId): FinancialTransaction {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->periodLockService->ensureOpen(
                        (int) $lockedProject->company_id,
                        $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        $projectId,
                        new DateTimeImmutable($transactionDate),
                    );

                    $lockedInvoice = $this->lockInvoice($invoiceId);

                    if ($lockedInvoice->status !== Invoice::STATUS_APPROVED) {
                        throw new DomainException('INVOICE_NOT_PAYABLE');
                    }

                    $netAmount = bcadd((string) $lockedInvoice->net_amount, '0', 2);
                    $existingReceived = $this->receivedAmountForInvoice($invoiceId);

                    if (bccomp(bcadd($existingReceived, $allocationAmount, 2), $netAmount, 2) > 0) {
                        throw new DomainException('FINANCE_ALLOCATION_EXCEEDS_REMAINING');
                    }

                    $transaction = FinancialTransaction::create([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'direction' => FinancialTransaction::DIRECTION_IN,
                        'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
                        'transaction_date' => $transactionDate,
                        'amount' => $amount,
                        'currency_code' => $currencyCode,
                        'exchange_rate_to_project' => $exchangeRate,
                        'amount_project_currency' => $amountProjectCurrency,
                        'allocation_amount' => $allocationAmount,
                        'allocation_currency_code' => $invoiceCurrency,
                        'rab_item_id' => null,
                        'purchase_order_id' => null,
                        'payable_id' => null,
                        'invoice_id' => $invoiceId,
                        'payroll_entry_id' => null,
                        'contract_id' => null,
                        'retention_stage' => null,
                        'counterparty_name' => null,
                        'reference' => $reference,
                        'notes' => $notes,
                        'recorded_by' => $actorId,
                    ]);

                    // Transisi Paid tergate berkas dalam transaksi
                    // yang sama: tulisan kas di atas termasuk dalam
                    // kumulatif yang dibaca transisi; gate belum
                    // lengkap mengembalikan false tanpa exception
                    // dan kas tetap ter-commit (ruling P3).
                    $this->invoiceService->transitionToPaidIfSettled($invoiceId, $actor);

                    return $transaction;
                });
            },
        );
    }

    /**
     * Catat pembayaran hutang: kas keluar `payable_payment`
     * teralokasi ke satu Payable Open/PartiallyPaid (Task 5).
     * `$data`: payable_id, transaction_date, amount,
     * currency_code?, reference?, notes? — field transfer
     * (`category`/`direction`/`allocation_*`/`rab_item_id`/
     * `purchase_order_id`/`invoice_id`/`payroll_entry_id`/
     * `contract_id`) pada `$data` diabaikan; service menurunkan
     * category=`payable_payment`, direction=`out`, payable_id,
     * purchase_order_id/rab_item_id dari snapshot payable
     * (jejak penelusuran, bukan komponen budget-actual), dan
     * project_id payable.
     *
     * Urutan pola Task 1/4: payable dimuat tanpa trashed
     * (`ModelNotFoundException`; Payable tanpa SoftDeletes),
     * scope strict aktor terhadap proyek payable, proyek tidak
     * Closed, status wajib Open|PartiallyPaid
     * (`PAYABLE_ALREADY_PAID` bila Paid), tanggal parse ketat,
     * nominal regex unsigned > 0 maksimal 2dp, mata uang
     * (kosong = mata uang payable), snapshot kurs transaksi ke
     * proyek dan konversi alokasi ke mata uang payable pada
     * `transaction_date` (sama mata uang = nominal apa adanya;
     * rate kembar dipakai ulang bila payable se-mata-uang
     * proyek, tanpa toleransi pembulatan), lalu `ensureOpen`
     * fail-fast. Satu `DB::transaction` dalam
     * `runWith(scope proyek, aktor)` mengunci proyek lalu
     * payable, memeriksa ulang scope/Closed/`ensureOpen`/
     * status, menolak kumulatif existing + alokasi baru >
     * `Payable::computedAmount()` dalam mata uang payable
     * (`FINANCE_ALLOCATION_EXCEEDS_REMAINING`) sebelum tulis
     * apa pun, menulis satu baris kas (audit generik
     * `created`), lalu memperbarui status payable dalam
     * transaksi yang sama: kumulatif == nominal -> `Paid`,
     * kumulatif > 0 dan < nominal -> `PartiallyPaid`. Bila
     * status berubah, tepat satu audit manual
     * `paid`/`partially_paid` pada Payable (observer generik
     * ditekan); status yang tetap `PartiallyPaid` tidak
     * menulis audit target. Pembayaran parsial didukung.
     * Return transaksi kas yang ditulis.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek payable
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | EXCHANGE_RATE_NOT_FOUND | PAYABLE_ALREADY_PAID | FINANCE_ALLOCATION_EXCEEDS_REMAINING
     * @throws ModelNotFoundException Bila payable/proyek tidak ada atau terarsip
     * @throws ValidationException Bila transaction_date/amount/currency_code tidak valid
     */
    public function payPayable(array $data, User $actor): FinancialTransaction
    {
        $payable = $this->findPayableForPayment($data['payable_id'] ?? null);
        $project = $this->findProject((int) $payable->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertPayableIsPayable((string) $payable->status);

        $transactionDate = $this->parseDate($data['transaction_date'] ?? null, 'transaction_date');

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $projectId = (int) $project->id;
        $payableId = (int) $payable->id;
        $actorId = (int) $actor->getAuthIdentifier();
        $transactionDateAt = new DateTimeImmutable($transactionDate);

        $amount = $this->normalizeAmount($data['amount'] ?? null);
        $payableCurrency = strtoupper(trim((string) $payable->currency_code));
        $currencyCode = $this->resolveCurrencyCode($data['currency_code'] ?? null, $payableCurrency);

        $projectCurrency = strtoupper(trim((string) $project->currency_code));

        if ($currencyCode === $payableCurrency) {
            $allocationAmount = $amount;
            $exchangeRate = $currencyCode === $projectCurrency
                ? '1.000000'
                : $this->snapshotRateOrFail($currencyCode, $projectCurrency, $transactionDate, $companyId);
        } else {
            $allocationRate = $this->snapshotRateOrFail($currencyCode, $payableCurrency, $transactionDate, $companyId);
            $allocationAmount = bcmul($amount, $allocationRate, 2);
            $exchangeRate = $payableCurrency === $projectCurrency
                ? $allocationRate
                : ($currencyCode === $projectCurrency
                    ? '1.000000'
                    : $this->snapshotRateOrFail($currencyCode, $projectCurrency, $transactionDate, $companyId));
        }

        $amountProjectCurrency = bcmul($amount, $exchangeRate, 2);

        // ensureOpen fail-fast sesudah snapshot, sebelum tulis apa pun.
        $this->periodLockService->ensureOpen($companyId, $branchId, $projectId, $transactionDateAt);

        $reference = $this->normalizeNullableText($data['reference'] ?? null);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $payableId, $payableCurrency, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $allocationAmount, $reference, $notes, $actor, $actorId): FinancialTransaction {
                return DB::transaction(function () use ($projectId, $payableId, $payableCurrency, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $allocationAmount, $reference, $notes, $actor, $actorId): FinancialTransaction {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->periodLockService->ensureOpen(
                        (int) $lockedProject->company_id,
                        $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        $projectId,
                        new DateTimeImmutable($transactionDate),
                    );

                    $lockedPayable = $this->lockPayable($payableId);
                    $this->assertPayableIsPayable((string) $lockedPayable->status);

                    $nominal = bcadd($lockedPayable->computedAmount(), '0', 2);
                    $existingPaid = $this->paidAmountForPayable($payableId);

                    if (bccomp(bcadd($existingPaid, $allocationAmount, 2), $nominal, 2) > 0) {
                        throw new DomainException('FINANCE_ALLOCATION_EXCEEDS_REMAINING');
                    }

                    $transaction = FinancialTransaction::create([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'direction' => FinancialTransaction::DIRECTION_OUT,
                        'category' => FinancialTransaction::CATEGORY_PAYABLE_PAYMENT,
                        'transaction_date' => $transactionDate,
                        'amount' => $amount,
                        'currency_code' => $currencyCode,
                        'exchange_rate_to_project' => $exchangeRate,
                        'amount_project_currency' => $amountProjectCurrency,
                        'allocation_amount' => $allocationAmount,
                        'allocation_currency_code' => $payableCurrency,
                        'rab_item_id' => $lockedPayable->rab_item_id !== null ? (int) $lockedPayable->rab_item_id : null,
                        'purchase_order_id' => $lockedPayable->purchase_order_id !== null ? (int) $lockedPayable->purchase_order_id : null,
                        'payable_id' => $payableId,
                        'invoice_id' => null,
                        'payroll_entry_id' => null,
                        'contract_id' => null,
                        'retention_stage' => null,
                        'counterparty_name' => null,
                        'reference' => $reference,
                        'notes' => $notes,
                        'recorded_by' => $actorId,
                    ]);

                    // Transisi status turunan kumulatif dalam
                    // transaksi yang sama sesudah tulisan kas:
                    // tepat satu audit manual hanya bila berubah.
                    $cumulative = bcadd($existingPaid, $allocationAmount, 2);
                    $beforeStatus = (string) $lockedPayable->status;
                    $newStatus = bccomp($cumulative, $nominal, 2) === 0
                        ? Payable::STATUS_PAID
                        : Payable::STATUS_PARTIALLY_PAID;
                    $event = $newStatus === Payable::STATUS_PAID ? 'paid' : 'partially_paid';

                    if ($newStatus !== $beforeStatus) {
                        $lockedPayable->status = $newStatus;
                        $lockedPayable->suppressNextAuditLog();
                        $lockedPayable->save();

                        $this->writePayableAudit($lockedPayable, $event, ['status' => $beforeStatus], [
                            'status' => $newStatus,
                        ], $actorId);
                    }

                    return $transaction;
                });
            },
        );
    }

    /**
     * Catat pembayaran upah: kas keluar `payroll_payment`
     * teralokasi ke satu PayrollEntry Open/PartiallyPaid
     * (Task 6). `$data`: payroll_entry_id, transaction_date,
     * amount, currency_code?, reference?, notes? — field
     * transfer (`category`/`direction`/`allocation_*`/
     * `rab_item_id`/`purchase_order_id`/`payable_id`/
     * `invoice_id`/`contract_id`) pada `$data` diabaikan;
     * service menurunkan category=`payroll_payment`,
     * direction=`out`, payroll_entry_id, rab_item_id dari
     * snapshot payroll (jejak penelusuran, bukan komponen
     * budget-actual), dan project_id payroll. Pembayaran
     * upah bukan Payable: jalur ini tidak menulis `payables`
     * dan tidak pernah mengisi `payable_id`.
     *
     * Urutan pola Task 1/4/5: payroll dimuat tanpa trashed
     * (`ModelNotFoundException`), scope strict aktor terhadap
     * proyek payroll, proyek tidak Closed, status wajib
     * Open|PartiallyPaid (`PAYROLL_ALREADY_PAID` bila Paid),
     * tanggal parse ketat, nominal regex unsigned > 0
     * maksimal 2dp, mata uang (kosong = mata uang payroll),
     * snapshot kurs transaksi ke proyek dan konversi alokasi
     * ke mata uang payroll pada `transaction_date` (sama mata
     * uang = nominal apa adanya; rate kembar dipakai ulang
     * bila payroll se-mata-uang proyek, tanpa toleransi
     * pembulatan), lalu `ensureOpen` fail-fast. Satu
     * `DB::transaction` dalam `runWith(scope proyek, aktor)`
     * mengunci proyek lalu payroll, memeriksa ulang
     * scope/Closed/`ensureOpen`/status, menolak kumulatif
     * existing + alokasi baru > `amount` payroll dalam mata
     * uang payroll (`FINANCE_ALLOCATION_EXCEEDS_REMAINING`)
     * sebelum tulis apa pun, menulis satu baris kas (audit
     * generik `created`), lalu memperbarui status payroll
     * dalam transaksi yang sama: kumulatif == amount ->
     * `Paid`, kumulatif > 0 dan < amount -> `PartiallyPaid`.
     * Bila status berubah, tepat satu audit manual
     * `paid`/`partially_paid` pada PayrollEntry (observer
     * generik ditekan); status yang tetap `PartiallyPaid`
     * tidak menulis audit target. Pembayaran parsial
     * didukung. Return transaksi kas yang ditulis.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek payroll
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | EXCHANGE_RATE_NOT_FOUND | PAYROLL_ALREADY_PAID | FINANCE_ALLOCATION_EXCEEDS_REMAINING
     * @throws ModelNotFoundException Bila payroll/proyek tidak ada atau terarsip
     * @throws ValidationException Bila transaction_date/amount/currency_code tidak valid
     */
    public function payPayroll(array $data, User $actor): FinancialTransaction
    {
        $payroll = $this->findPayrollForPayment($data['payroll_entry_id'] ?? null);
        $project = $this->findProject((int) $payroll->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);
        $this->assertPayrollIsPayable((string) $payroll->status);

        $transactionDate = $this->parseDate($data['transaction_date'] ?? null, 'transaction_date');

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $projectId = (int) $project->id;
        $payrollId = (int) $payroll->id;
        $actorId = (int) $actor->getAuthIdentifier();
        $transactionDateAt = new DateTimeImmutable($transactionDate);

        $amount = $this->normalizeAmount($data['amount'] ?? null);
        $payrollCurrency = strtoupper(trim((string) $payroll->currency_code));
        $currencyCode = $this->resolveCurrencyCode($data['currency_code'] ?? null, $payrollCurrency);

        $projectCurrency = strtoupper(trim((string) $project->currency_code));

        if ($currencyCode === $payrollCurrency) {
            $allocationAmount = $amount;
            $exchangeRate = $currencyCode === $projectCurrency
                ? '1.000000'
                : $this->snapshotRateOrFail($currencyCode, $projectCurrency, $transactionDate, $companyId);
        } else {
            $allocationRate = $this->snapshotRateOrFail($currencyCode, $payrollCurrency, $transactionDate, $companyId);
            $allocationAmount = bcmul($amount, $allocationRate, 2);
            $exchangeRate = $payrollCurrency === $projectCurrency
                ? $allocationRate
                : ($currencyCode === $projectCurrency
                    ? '1.000000'
                    : $this->snapshotRateOrFail($currencyCode, $projectCurrency, $transactionDate, $companyId));
        }

        $amountProjectCurrency = bcmul($amount, $exchangeRate, 2);

        // ensureOpen fail-fast sesudah snapshot, sebelum tulis apa pun.
        $this->periodLockService->ensureOpen($companyId, $branchId, $projectId, $transactionDateAt);

        $reference = $this->normalizeNullableText($data['reference'] ?? null);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $payrollId, $payrollCurrency, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $allocationAmount, $reference, $notes, $actor, $actorId): FinancialTransaction {
                return DB::transaction(function () use ($projectId, $payrollId, $payrollCurrency, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $allocationAmount, $reference, $notes, $actor, $actorId): FinancialTransaction {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->periodLockService->ensureOpen(
                        (int) $lockedProject->company_id,
                        $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        $projectId,
                        new DateTimeImmutable($transactionDate),
                    );

                    $lockedPayroll = $this->lockPayroll($payrollId);
                    $this->assertPayrollIsPayable((string) $lockedPayroll->status);

                    $nominal = bcadd((string) $lockedPayroll->amount, '0', 2);
                    $existingPaid = $this->paidAmountForPayroll($payrollId);

                    if (bccomp(bcadd($existingPaid, $allocationAmount, 2), $nominal, 2) > 0) {
                        throw new DomainException('FINANCE_ALLOCATION_EXCEEDS_REMAINING');
                    }

                    $transaction = FinancialTransaction::create([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'direction' => FinancialTransaction::DIRECTION_OUT,
                        'category' => FinancialTransaction::CATEGORY_PAYROLL_PAYMENT,
                        'transaction_date' => $transactionDate,
                        'amount' => $amount,
                        'currency_code' => $currencyCode,
                        'exchange_rate_to_project' => $exchangeRate,
                        'amount_project_currency' => $amountProjectCurrency,
                        'allocation_amount' => $allocationAmount,
                        'allocation_currency_code' => $payrollCurrency,
                        'rab_item_id' => $lockedPayroll->rab_item_id !== null ? (int) $lockedPayroll->rab_item_id : null,
                        'purchase_order_id' => null,
                        'payable_id' => null,
                        'invoice_id' => null,
                        'payroll_entry_id' => $payrollId,
                        'contract_id' => null,
                        'retention_stage' => null,
                        'counterparty_name' => null,
                        'reference' => $reference,
                        'notes' => $notes,
                        'recorded_by' => $actorId,
                    ]);

                    // Transisi status turunan kumulatif dalam
                    // transaksi yang sama sesudah tulisan kas:
                    // tepat satu audit manual hanya bila berubah.
                    $cumulative = bcadd($existingPaid, $allocationAmount, 2);
                    $beforeStatus = (string) $lockedPayroll->status;
                    $newStatus = bccomp($cumulative, $nominal, 2) === 0
                        ? PayrollEntry::STATUS_PAID
                        : PayrollEntry::STATUS_PARTIALLY_PAID;
                    $event = $newStatus === PayrollEntry::STATUS_PAID ? 'paid' : 'partially_paid';

                    if ($newStatus !== $beforeStatus) {
                        $lockedPayroll->status = $newStatus;
                        $lockedPayroll->suppressNextAuditLog();
                        $lockedPayroll->save();

                        $this->writePayrollAudit($lockedPayroll, $event, ['status' => $beforeStatus], [
                            'status' => $newStatus,
                        ], $actorId);
                    }

                    return $transaction;
                });
            },
        );
    }

    /**
     * Catat pelepasan retensi: kas keluar `retention_release`
     * level kontrak/proyek terjaga plafon tertahan (Task 7).
     * `$data`: project_id, contract_id, transaction_date,
     * amount, currency_code?, retention_stage?, reference?,
     * notes? — field transfer (`category`/`direction`/
     * `allocation_*`/`rab_item_id`/`purchase_order_id`/
     * `payable_id`/`invoice_id`/`payroll_entry_id`) pada
     * `$data` diabaikan; service menurunkan
     * category=`retention_release`, direction=`out`,
     * contract_id, dan memaksa null pada field-field itu.
     * Amount pelepasan adalah nominal payload tervalidasi:
     * `amount_project_currency` hasil konversi snapshot kurs
     * wajib <= `bcsub(held, released_before, 2)` (plafon total
     * tertahan tetap gerbang pertama). Sejak Task 7 Tahap 8,
     * bila jadwal kontrak terisi dan tahap pelepasan ditemukan
     * pada jadwal, berlaku pula cap persen tahap
     * `percent × Contract::currentValue()` untuk pelepasan
     * BARU saja (grandfather: baris historis tidak pernah
     * dihitung ulang/ditolak retroaktif — ia hanya terhitung
     * sebagai konsumsi cap), dan khusus tahap PHO/FHO catatan
     * serah terima bertipe sama bertanggal <= tanggal
     * pelepasan wajib ada, plus BA gate-usable bila conditions
     * tahap tidak kosong; persen jadwal tidak valid numerik /
     * negatif / > 100 fail-closed sebagai cap 0. Jadwal
     * kosong/null atau stage null mempertahankan perilaku
     * Tahap 7 utuh (stage bebas, plafon total saja).
     *
     * Urutan pola Task 1/5/6: proyek dan kontrak dimuat tanpa
     * trashed (`ModelNotFoundException`), scope strict aktor
     * terhadap proyek, proyek tidak Closed (`PROJECT_CLOSED`
     * — brief Task 7 mengunci Closed menolak pelepasan,
     * tanpa pengecualian sesudah serah-terima), kontrak wajib
     * milik proyek (`RETENTION_CONTRACT_MISMATCH`), stage
     * terisi (trim) wajib sama persis dengan salah satu
     * `stage` jadwal bila jadwal tidak null/kosong
     * (`RETENTION_RELEASE_STAGE_UNKNOWN`; jadwal kosong/null
     * menerima stage bebas sebagai data), tanggal parse
     * ketat, nominal regex unsigned > 0 maksimal 2dp, mata
     * uang (kosong = mata uang proyek), snapshot kurs
     * transaksi ke proyek pada `transaction_date`, lalu
     * `ensureOpen` fail-fast. Satu `DB::transaction` dalam
     * `runWith(scope proyek, aktor)` mengunci proyek lalu
     * kontrak, memeriksa ulang scope/Closed/`ensureOpen`/
     * kepemilikan kontrak/stage pada angka terkunci, menolak
     * `amount_project_currency` baru > sisa plafon
     * `bcsub(held, released_before, 2)`
     * (`RETENTION_RELEASE_EXCEEDS_HELD`) sebelum tulis apa
     * pun, lalu gate tahap Tahap 8 (cap persen tahap, lalu
     * catatan/BA serah terima untuk PHO/FHO), lalu menulis
     * satu baris kas (audit generik `created` observer adalah
     * satu-satunya audit).
     * `held` = Σ `Invoice.retention_amount` invoice proyek
     * berstatus Approved|Paid (bcadd 2dp; Draft/Submitted/
     * Rejected/Cancelled tidak menahan apa pun);
     * `released_before` = Σ `amount_project_currency`
     * transaksi `retention_release` proyek itu. Return
     * transaksi kas yang ditulis.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED | EXCHANGE_RATE_NOT_FOUND | RETENTION_CONTRACT_MISMATCH | RETENTION_RELEASE_STAGE_UNKNOWN | RETENTION_RELEASE_EXCEEDS_HELD | RETENTION_RELEASE_STAGE_CAP_EXCEEDED | HANDOVER_NOT_RECORDED | HANDOVER_MINUTES_REQUIRED
     * @throws ModelNotFoundException Bila proyek/kontrak tidak ada atau terarsip
     * @throws ValidationException Bila project_id/transaction_date/amount/currency_code tidak valid
     */
    public function releaseRetention(array $data, User $actor): FinancialTransaction
    {
        $project = $this->findProjectForWrite($data['project_id'] ?? null);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $contract = $this->findContractForRelease($data['contract_id'] ?? null);
        $this->assertContractBelongsToProject($contract, (int) $project->id);

        $retentionStage = $this->normalizeNullableText($data['retention_stage'] ?? null);
        $this->assertRetentionStageKnown($retentionStage, $contract->retention_release_schedule);

        $transactionDate = $this->parseDate($data['transaction_date'] ?? null, 'transaction_date');

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $projectId = (int) $project->id;
        $contractId = (int) $contract->id;
        $actorId = (int) $actor->getAuthIdentifier();
        $transactionDateAt = new DateTimeImmutable($transactionDate);

        $amount = $this->normalizeAmount($data['amount'] ?? null);
        $projectCurrency = strtoupper(trim((string) $project->currency_code));
        $currencyCode = $this->resolveCurrencyCode($data['currency_code'] ?? null, $projectCurrency);
        $exchangeRate = $this->snapshotRateOrFail($currencyCode, $projectCurrency, $transactionDate, $companyId);
        $amountProjectCurrency = bcmul($amount, $exchangeRate, 2);

        // ensureOpen fail-fast sesudah snapshot, sebelum tulis apa pun.
        $this->periodLockService->ensureOpen($companyId, $branchId, $projectId, $transactionDateAt);

        $reference = $this->normalizeNullableText($data['reference'] ?? null);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($projectId, $contractId, $retentionStage, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $reference, $notes, $actor, $actorId): FinancialTransaction {
                return DB::transaction(function () use ($projectId, $contractId, $retentionStage, $transactionDate, $amount, $currencyCode, $exchangeRate, $amountProjectCurrency, $reference, $notes, $actor, $actorId): FinancialTransaction {
                    $lockedProject = $this->lockProject($projectId);
                    $this->assertWithinStrictScope($actor, $lockedProject);
                    $this->assertProjectNotClosed($lockedProject);
                    $this->periodLockService->ensureOpen(
                        (int) $lockedProject->company_id,
                        $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        $projectId,
                        new DateTimeImmutable($transactionDate),
                    );

                    $lockedContract = $this->lockContract($contractId);
                    $this->assertContractBelongsToProject($lockedContract, $projectId);
                    $this->assertRetentionStageKnown($retentionStage, $lockedContract->retention_release_schedule);

                    $held = $this->heldRetentionForProject($projectId);
                    $releasedBefore = $this->releasedRetentionForProject($projectId);
                    $remaining = bcsub($held, $releasedBefore, 2);

                    if (bccomp($amountProjectCurrency, $remaining, 2) > 0) {
                        throw new DomainException('RETENTION_RELEASE_EXCEEDS_HELD');
                    }

                    // Gate tahap Tahap 8 SESUDAH plafon tertahan
                    // existing (gerbang pertama), sebelum tulis kas.
                    $this->assertRetentionStageGate(
                        $lockedContract,
                        $projectId,
                        $retentionStage,
                        $transactionDate,
                        $amountProjectCurrency,
                    );

                    return FinancialTransaction::create([
                        'company_id' => (int) $lockedProject->company_id,
                        'branch_id' => $lockedProject->branch_id !== null ? (int) $lockedProject->branch_id : null,
                        'project_id' => $projectId,
                        'direction' => FinancialTransaction::DIRECTION_OUT,
                        'category' => FinancialTransaction::CATEGORY_RETENTION_RELEASE,
                        'transaction_date' => $transactionDate,
                        'amount' => $amount,
                        'currency_code' => $currencyCode,
                        'exchange_rate_to_project' => $exchangeRate,
                        'amount_project_currency' => $amountProjectCurrency,
                        'allocation_amount' => null,
                        'allocation_currency_code' => null,
                        'rab_item_id' => null,
                        'purchase_order_id' => null,
                        'payable_id' => null,
                        'invoice_id' => null,
                        'payroll_entry_id' => null,
                        'contract_id' => $contractId,
                        'retention_stage' => $retentionStage,
                        'counterparty_name' => null,
                        'reference' => $reference,
                        'notes' => $notes,
                        'recorded_by' => $actorId,
                    ]);
                });
            },
        );
    }

    /**
     * Kategori manual wajib salah satu MANUAL_CATEGORIES;
     * kategori sistem (termasuk yang sah secara vocabulary)
     * ditolak di jalur manual.
     *
     * @throws ValidationException field category
     */
    private function resolveManualCategory(mixed $value): string
    {
        if (! is_string($value) || ! in_array(trim($value), FinancialTransaction::MANUAL_CATEGORIES, true)) {
            throw ValidationException::withMessages([
                'category' => ['Kategori kas manual harus direct_cost, overhead, other_income, atau other_expense.'],
            ]);
        }

        return trim($value);
    }

    /**
     * Amount kas wajib teks/int desimal unsigned regex plan
     * `^\d+(\.\d+)?$` sesudah trim (eksponen, tanda, dan
     * pemisah ribuan ditolak sebelum bcmath), maksimal 2
     * digit desimal tanpa pembulatan diam-diam,
     * dinormalisasi bcadd skala 2, dan > 0.
     *
     * @throws ValidationException field amount
     */
    private function normalizeAmount(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'amount' => ['Amount kas wajib berupa teks angka desimal.'],
            ]);
        }

        $trimmed = trim($value);

        if (preg_match('/^\d+(\.\d+)?$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'amount' => ['Amount kas wajib angka desimal tanpa tanda atau eksponen.'],
            ]);
        }

        $decimalPart = str_contains($trimmed, '.')
            ? substr($trimmed, (int) strpos($trimmed, '.') + 1)
            : '';

        if (strlen($decimalPart) > 2) {
            throw ValidationException::withMessages([
                'amount' => ['Amount kas maksimal 2 digit desimal.'],
            ]);
        }

        $normalized = bcadd($trimmed, '0', 2);

        if (bccomp($normalized, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Amount kas wajib lebih dari nol.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Mata uang transaksi: kosong mengikuti mata uang
     * default pemanggil (proyek untuk kas manual, invoice
     * untuk penerimaan termin); selain itu uppercase trim
     * non-kosong. Keberadaan di tabel currencies tidak
     * digerbang (pola
     * StockService::requireCurrencyCode); gerbangnya adalah
     * snapshot kurs sesudahnya.
     *
     * @throws ValidationException field currency_code
     */
    private function resolveCurrencyCode(mixed $value, string $defaultCurrency): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $defaultCurrency;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'currency_code' => ['Mata uang kas harus berupa kode teks.'],
            ]);
        }

        return strtoupper(trim($value));
    }

    /**
     * RabItem kas manual: kosong menjadi null. Selain
     * direct_cost, rab_item_id terisi ditolak
     * ValidationException field `rab_item_id` (overhead hanya
     * level proyek; other_* tanpa alokasi RAB). direct_cost
     * dengan rab_item_id terisi wajib RabItem tanpa trashed
     * se-proyek dan se-company; status revisi induk tidak
     * diperiksa (pola StockService::resolveUsableRabItem).
     *
     * @throws DomainException FINANCE_RAB_ITEM_NOT_USABLE
     * @throws ValidationException field rab_item_id
     */
    private function resolveRabItemId(mixed $value, string $category, Project $project): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if ($category !== FinancialTransaction::CATEGORY_DIRECT_COST) {
            throw ValidationException::withMessages([
                'rab_item_id' => ['Item RAB hanya boleh diisi untuk kas direct_cost.'],
            ]);
        }

        $itemId = $this->positiveId($value);
        $item = $itemId !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($itemId)
            : null;

        if ($item === null
            || (int) $item->project_id !== (int) $project->id
            || (int) $item->company_id !== (int) $project->company_id) {
            throw new DomainException('FINANCE_RAB_ITEM_NOT_USABLE');
        }

        return (int) $item->id;
    }

    /**
     * PO kas manual opsional: kosong menjadi null; terisi
     * wajib PO tanpa trashed milik proyek yang sama.
     *
     * @throws DomainException FINANCE_PURCHASE_ORDER_NOT_USABLE
     */
    private function resolvePurchaseOrderId(mixed $value, Project $project): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        $purchaseOrderId = $this->positiveId($value);
        $purchaseOrder = $purchaseOrderId !== null
            ? PurchaseOrder::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($purchaseOrderId)
            : null;

        if ($purchaseOrder === null || (int) $purchaseOrder->project_id !== (int) $project->id) {
            throw new DomainException('FINANCE_PURCHASE_ORDER_NOT_USABLE');
        }

        return (int) $purchaseOrder->id;
    }

    /**
     * Snapshot kurs beku dari mata uang transaksi ke mata
     * uang target pada tanggal transaksi untuk company
     * proyek; sama mata uang selalu `1.000000` (pola
     * CurrencyService::snapshotRate). Helper lahir di task
     * ini dan dipakai ulang konversi proyek/alokasi task
     * pemiliknya.
     *
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND
     */
    private function snapshotRateOrFail(string $fromCurrency, string $toCurrency, string $transactionDate, int $companyId): string
    {
        $rate = $this->currencyService->snapshotRate(
            $fromCurrency,
            $toCurrency,
            new DateTimeImmutable($transactionDate),
            $companyId,
        );

        if ($rate === null) {
            throw new DomainException('EXCHANGE_RATE_NOT_FOUND');
        }

        return $rate;
    }

    /**
     * Konversi nominal ke mata uang target dengan snapshot
     * kurs `snapshotRate` dan bcmul skala 2 tanpa toleransi
     * pembulatan (helper lahir di task ini untuk dipakai
     * ulang jalur alokasi Task 4-7; amount_project_currency
     * kas manual memakai bcmul pada rate snapshot yang sama
     * di createManual).
     *
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND
     */
    private function convertAmount(string $amount, string $fromCurrency, string $toCurrency, string $transactionDate, int $companyId): string
    {
        $rate = $this->snapshotRateOrFail($fromCurrency, $toCurrency, $transactionDate, $companyId);

        return bcmul($amount, $rate, 2);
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

    private function findProjectForWrite(mixed $value): Project
    {
        $projectId = $this->positiveId($value);

        if ($projectId === null) {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib dipilih.'],
            ]);
        }

        return $this->findProject($projectId);
    }

    private function findInvoiceForReceipt(mixed $value): Invoice
    {
        $invoiceId = $this->positiveId($value);

        if ($invoiceId === null) {
            throw new ModelNotFoundException;
        }

        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak invoice terarsip (ModelNotFound).
        return Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($invoiceId);
    }

    /**
     * Ambil invoice terkunci untuk penulis penerimaan termin
     * (pola InvoiceService::lockInvoiceForWrite tanpa cek
     * proyek — proyek sudah dikunci lebih dulu di sini).
     * Wajib dipanggil di dalam DB::transaction sesudah
     * lockProject proyek yang sama.
     */
    private function lockInvoice(int $invoiceId): Invoice
    {
        /** @var Invoice */
        return Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($invoiceId);
    }

    /**
     * Kumulatif diterima termin: Σ `allocation_amount` kas
     * berkategori `termin_receipt` tertaut invoice, bcadd
     * 2dp (`0.00` bila belum ada; pola
     * InvoiceService::receivedAmount untuk plafon di sini).
     */
    private function receivedAmountForInvoice(int $invoiceId): string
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

    private function findPayableForPayment(mixed $value): Payable
    {
        $payableId = $this->positiveId($value);

        if ($payableId === null) {
            throw new ModelNotFoundException;
        }

        // Lookup tanpa global scope konteks ambient. Payable
        // sengaja tanpa SoftDeletes: tidak ada keadaan trashed
        // untuk ditolak di sini.
        return Payable::query()
            ->withoutGlobalScopes()
            ->findOrFail($payableId);
    }

    /**
     * Ambil payable terkunci untuk penulis pembayaran hutang
     * (pola `lockInvoice`): proyek dikunci lebih dulu di
     * pemanggil. Wajib dipanggil di dalam DB::transaction
     * sesudah lockProject proyek yang sama.
     */
    private function lockPayable(int $payableId): Payable
    {
        /** @var Payable */
        return Payable::query()
            ->withoutGlobalScopes()
            ->lockForUpdate()
            ->findOrFail($payableId);
    }

    /**
     * Status payable yang masih boleh dibayar: Open atau
     * PartiallyPaid; sisanya (Paid terminal) ditolak.
     *
     * @throws DomainException PAYABLE_ALREADY_PAID
     */
    private function assertPayableIsPayable(string $status): void
    {
        if (! in_array($status, [Payable::STATUS_OPEN, Payable::STATUS_PARTIALLY_PAID], true)) {
            throw new DomainException('PAYABLE_ALREADY_PAID');
        }
    }

    /**
     * Kumulatif terbayar hutang: Σ `allocation_amount` kas
     * berkategori `payable_payment` tertaut payable, bcadd
     * 2dp (`0.00` bila belum ada).
     */
    private function paidAmountForPayable(int $payableId): string
    {
        $total = '0.00';
        $amounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('payable_id', $payableId)
            ->where('category', FinancialTransaction::CATEGORY_PAYABLE_PAYMENT)
            ->whereNotNull('allocation_amount')
            ->pluck('allocation_amount');

        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Tulis satu baris audit domain transisi status payable
     * yang ter-scope company/branch payable dengan aktor
     * eksplisit, dalam runWith scope payable (pola
     * InvoiceService::writeAudit).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writePayableAudit(Payable $payable, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $payable->company_id,
            $payable->branch_id !== null ? (int) $payable->branch_id : null,
            $actorId,
            function () use ($payable, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    Payable::class,
                    (int) $payable->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }

    private function findPayrollForPayment(mixed $value): PayrollEntry
    {
        $payrollId = $this->positiveId($value);

        if ($payrollId === null) {
            throw new ModelNotFoundException;
        }

        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak payroll terarsip (ModelNotFound).
        return PayrollEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($payrollId);
    }

    /**
     * Ambil payroll terkunci untuk penulis pembayaran upah
     * (pola `lockPayable`): proyek dikunci lebih dulu di
     * pemanggil. Wajib dipanggil di dalam DB::transaction
     * sesudah lockProject proyek yang sama.
     */
    private function lockPayroll(int $payrollId): PayrollEntry
    {
        /** @var PayrollEntry */
        return PayrollEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($payrollId);
    }

    /**
     * Status payroll yang masih boleh dibayar: Open atau
     * PartiallyPaid; sisanya (Paid terminal) ditolak.
     *
     * @throws DomainException PAYROLL_ALREADY_PAID
     */
    private function assertPayrollIsPayable(string $status): void
    {
        if (! in_array($status, [PayrollEntry::STATUS_OPEN, PayrollEntry::STATUS_PARTIALLY_PAID], true)) {
            throw new DomainException('PAYROLL_ALREADY_PAID');
        }
    }

    /**
     * Kumulatif terbayar upah: Σ `allocation_amount` kas
     * berkategori `payroll_payment` tertaut payroll, bcadd
     * 2dp (`0.00` bila belum ada).
     */
    private function paidAmountForPayroll(int $payrollId): string
    {
        $total = '0.00';
        $amounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('payroll_entry_id', $payrollId)
            ->where('category', FinancialTransaction::CATEGORY_PAYROLL_PAYMENT)
            ->whereNotNull('allocation_amount')
            ->pluck('allocation_amount');

        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Tulis satu baris audit domain transisi status payroll
     * yang ter-scope company/branch payroll dengan aktor
     * eksplisit, dalam runWith scope payroll (pola
     * `writePayableAudit`).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writePayrollAudit(PayrollEntry $payroll, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $payroll->company_id,
            $payroll->branch_id !== null ? (int) $payroll->branch_id : null,
            $actorId,
            function () use ($payroll, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    PayrollEntry::class,
                    (int) $payroll->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }

    private function findContractForRelease(mixed $value): Contract
    {
        $contractId = $this->positiveId($value);

        if ($contractId === null) {
            throw new ModelNotFoundException;
        }

        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak kontrak terarsip (ModelNotFound).
        return Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($contractId);
    }

    /**
     * Ambil kontrak terkunci untuk penulis pelepasan retensi
     * (pola `lockPayroll`): proyek dikunci lebih dulu di
     * pemanggil. Wajib dipanggil di dalam DB::transaction
     * sesudah lockProject proyek yang sama.
     */
    private function lockContract(int $contractId): Contract
    {
        /** @var Contract */
        return Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($contractId);
    }

    /**
     * Kontrak pelepasan wajib milik proyek yang sama dengan
     * proyek pelepasan.
     *
     * @throws DomainException RETENTION_CONTRACT_MISMATCH
     */
    private function assertContractBelongsToProject(Contract $contract, int $projectId): void
    {
        if ((int) $contract->project_id !== $projectId) {
            throw new DomainException('RETENTION_CONTRACT_MISMATCH');
        }
    }

    /**
     * Stage pelepasan terisi wajib sama persis dengan salah
     * satu `stage` pada `retention_release_schedule` kontrak
     * bila jadwal tidak null dan tidak kosong. Stage kosong
     * atau jadwal kosong/null lolos: stage kosong disimpan
     * null, stage bebas pada jadwal kosong disimpan sebagai
     * data. Persen jadwal tidak dibaca di sini.
     *
     * @throws DomainException RETENTION_RELEASE_STAGE_UNKNOWN
     */
    private function assertRetentionStageKnown(?string $retentionStage, mixed $schedule): void
    {
        if ($retentionStage === null || ! is_array($schedule) || $schedule === []) {
            return;
        }

        foreach ($schedule as $item) {
            if (is_array($item) && trim((string) ($item['stage'] ?? '')) === $retentionStage) {
                return;
            }
        }

        throw new DomainException('RETENTION_RELEASE_STAGE_UNKNOWN');
    }

    /**
     * Gate tahap retensi Tahap 8 untuk pelepasan BARU (Task 7):
     * dipanggil di dalam transaksi existing SESUDAH plafon tertahan
     * existing dan SEBELUM tulis baris kas. Berlaku hanya bila
     * `retention_stage` terisi DAN jadwal kontrak terisi/tidak
     * kosong DAN entri tahap ditemukan; selain itu perilaku lama
     * utuh. Urutan: (1) cap `percent × currentValue()` terhadap
     * jumlah pelepasan tahap yang sama yang sudah tercatat
     * (historis terhitung sebagai konsumsi, tidak pernah ditolak
     * retroaktif); (2) khusus tahap persis PHO/FHO, catatan serah
     * terima bertipe sama bertanggal <= tanggal pelepasan wajib
     * ada, dan bila conditions tahap terisi BA gate-usable wajib
     * ada. Catatan serah terima dibaca lewat ProjectHandoverService
     * pemiliknya.
     *
     * @throws DomainException RETENTION_RELEASE_STAGE_CAP_EXCEEDED | HANDOVER_NOT_RECORDED | HANDOVER_MINUTES_REQUIRED
     */
    private function assertRetentionStageGate(
        Contract $contract,
        int $projectId,
        ?string $retentionStage,
        string $transactionDate,
        string $amountProjectCurrency,
    ): void {
        if ($retentionStage === null) {
            return;
        }

        $schedule = $contract->retention_release_schedule;

        if (! is_array($schedule) || $schedule === []) {
            return;
        }

        $entry = null;

        foreach ($schedule as $item) {
            if (is_array($item) && trim((string) ($item['stage'] ?? '')) === $retentionStage) {
                $entry = $item;
                break;
            }
        }

        if ($entry === null) {
            // Stage-known existing sudah menolak tahap tak dikenal;
            // tanpa entri tidak ada gate tambahan (defensive).
            return;
        }

        $cap = bcmul(
            $contract->currentValue(),
            bcdiv($this->resolveSchedulePercent($entry['percent'] ?? null), '100', 6),
            2,
        );
        $stageReleasedBefore = $this->releasedRetentionForProjectStage($projectId, (int) $contract->id, $retentionStage);

        if (bccomp(bcadd($stageReleasedBefore, $amountProjectCurrency, 2), $cap, 2) > 0) {
            throw new DomainException('RETENTION_RELEASE_STAGE_CAP_EXCEEDED');
        }

        if ($retentionStage === 'PHO' || $retentionStage === 'FHO') {
            if (! $this->projectHandoverService->hasRecorded($projectId, $retentionStage, new DateTimeImmutable($transactionDate))) {
                throw new DomainException('HANDOVER_NOT_RECORDED');
            }

            if ($this->scheduleConditionsRequireMinutes($entry['conditions'] ?? null)
                && ! $this->projectHandoverService->hasUsableMinutes($projectId, $retentionStage)) {
                throw new DomainException('HANDOVER_MINUTES_REQUIRED');
            }
        }
    }

    /**
     * Persen jadwal tidak valid numerik / negatif / > 100 pada data
     * kontrak lama fail-closed sebagai cap 0 — executor tidak
     * mengarang normalisasi baru. Bentuk yang diterima hanya
     * desimal unsigned polos yang dapat dibaca bcmath.
     */
    private function resolveSchedulePercent(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return '0';
        }

        $trimmed = trim($value);

        if (preg_match('/^\d+(\.\d+)?$/', $trimmed) !== 1) {
            return '0';
        }

        $scale = str_contains($trimmed, '.')
            ? max(2, strlen(substr($trimmed, (int) strpos($trimmed, '.') + 1)))
            : 2;

        return bccomp($trimmed, '100', $scale) > 0 ? '0' : $trimmed;
    }

    /**
     * Conditions tahap terisi sesudah normalisasi: list dengan
     * entri teks non-kosong (atau string non-kosong) mensyaratkan
     * BA gate-usable; list kosong / entri kosong saja tidak.
     */
    private function scheduleConditionsRequireMinutes(mixed $conditions): bool
    {
        if (is_string($conditions)) {
            return trim($conditions) !== '';
        }

        if (! is_array($conditions)) {
            return false;
        }

        foreach ($conditions as $condition) {
            if (is_string($condition) && trim($condition) !== '') {
                return true;
            }

            if (! is_string($condition) && $condition !== null && $condition !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Retensi sudah terlepas untuk satu tahap pada satu kontrak:
     * Σ `amount_project_currency` kas `retention_release`
     * proyek+kontrak itu dengan `retention_stage` sama persis,
     * bcadd 2dp. Baris lama hanya dihitung sebagai konsumsi cap.
     */
    private function releasedRetentionForProjectStage(int $projectId, int $contractId, string $retentionStage): string
    {
        $total = '0.00';
        $amounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('contract_id', $contractId)
            ->where('category', FinancialTransaction::CATEGORY_RETENTION_RELEASE)
            ->where('retention_stage', $retentionStage)
            ->pluck('amount_project_currency');

        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Retensi tertahan proyek: Σ `retention_amount` invoice
     * proyek berstatus Approved|Paid, bcadd 2dp (`0.00` bila
     * belum ada). Invoice Draft/Submitted/Rejected/Cancelled
     * dan invoice terarsip tidak menahan apa pun (pola
     * `receivedAmountForInvoice`).
     */
    private function heldRetentionForProject(int $projectId): string
    {
        $total = '0.00';
        $amounts = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->whereIn('status', [Invoice::STATUS_APPROVED, Invoice::STATUS_PAID])
            ->pluck('retention_amount');

        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Retensi sudah terlepas proyek: Σ `amount_project_currency`
     * kas berkategori `retention_release` proyek itu, bcadd
     * 2dp (`0.00` bila belum ada; pola `paidAmountForPayable`).
     */
    private function releasedRetentionForProject(int $projectId): string
    {
        $total = '0.00';
        $amounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('category', FinancialTransaction::CATEGORY_RETENTION_RELEASE)
            ->pluck('amount_project_currency');

        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', 2), 2);
        }

        return bcadd($total, '0', 2);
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
     * Ambil proyek terkunci untuk penulis kas (pola
     * StockService::lockProject): baris proyek dikunci
     * lockForUpdate agar pemeriksaan ulang otoritatif pada
     * angka terkunci. Wajib dipanggil di dalam DB::transaction.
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
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek kas.');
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
