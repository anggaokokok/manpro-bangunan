<?php

namespace App\Domains\Reports\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use Barryvdh\DomPDF\Facade\Pdf;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Baris ekspor register kunci (Task 4 Tahap 8): kas, termin,
 * hutang, budget-actual, dan data kurva sebagai permukaan baca
 * READ-ONLY MURNI. Setiap method mengembalikan
 * `list<array<string,string>>` berkunci persis heading ekspornya;
 * export class Excel dan PDF adalah pembungkus tipis atas baris
 * yang sama — tidak ada hitungan kedua pada jalur mana pun.
 *
 * Sumber baris adalah data pemilik apa adanya:
 *   - transaksi/invoice/payable dibaca query-without-global-scopes
 *     terfilter scope baca lenient aktor (pola populasi Task 2:
 *     platform tanpa filter; terikat company hanya se-company;
 *     terikat cabang hanya proyek cabangnya atau level company);
 *   - diterima termin dari InvoiceService::receivedAmount;
 *   - sisa hutang per payable = computedAmount() - Σ
 *     allocation_amount kas payable_payment (definisi
 *     PayableService::outstandingByCurrency pemiliknya);
 *   - budget-actual dari BudgetActualService::forProject dan
 *     kurva dari SCurveService::forProject apa adanya, termasuk
 *     EXCHANGE_RATE_NOT_FOUND yang diteruskan fail-closed.
 *
 * Sisa termin ter-pin ruling Oscar P-7: Approved|Paid ->
 * neto - diterima (bcsub 2dp); status lain -> '' (string
 * kosong). Scope: proyek eksplisit di luar withinReadScope ->
 * AuthorizationException; proyek null hanya memuat proyek
 * terbaca aktor. Aksi ekspor tidak pernah menulis model; gerbang
 * permission-nya adalah reports.exports.create di lapisan
 * Filament, bukan permission update resource pemilik.
 */
class ReportExportService
{
    use ChecksCompanyBranch;

    public function __construct(
        private readonly BudgetActualService $budgetActualService,
        private readonly SCurveService $sCurveService,
        private readonly InvoiceService $invoiceService,
    ) {}

    /**
     * Register kas terurut transaction_date,id.
     *
     * @return list<array<string, string>>
     *
     * @throws AuthorizationException Bila proyek eksplisit di luar withinReadScope aktor
     * @throws ModelNotFoundException Bila proyek eksplisit tidak ditemukan/terarsip
     * @throws ValidationException Bila tanggal tidak ketat Y-m-d atau from > to (field date_from/date_to)
     */
    public function transactionRows(User $actor, ?int $projectId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $this->validateDateRange($dateFrom, $dateTo);
        $projects = $this->readableProjects($actor, $projectId);

        $query = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->whereIn('project_id', $this->projectIds($projects))
            ->orderBy('transaction_date')
            ->orderBy('id');

        if ($dateFrom !== null) {
            $query->whereDate('transaction_date', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate('transaction_date', '<=', $dateTo);
        }

        $transactions = $query->get();
        $rabCodes = $this->rabCodes($transactions->pluck('rab_item_id')->filter()->unique()->all());
        $projectById = $this->projectById($projects);

        $rows = [];
        foreach ($transactions as $transaction) {
            $project = $projectById[(int) $transaction->project_id] ?? null;
            $rows[] = [
                'tanggal' => $this->toDateString($transaction->transaction_date),
                'kode_proyek' => $project !== null ? (string) $project->code : '',
                'arah' => (string) $transaction->direction,
                'kategori' => (string) $transaction->category,
                'nominal' => $this->money($transaction->amount),
                'mata_uang' => $this->text($transaction->currency_code),
                'nominal_mata_uang_proyek' => $this->money($transaction->amount_project_currency),
                'mata_uang_proyek' => $project !== null ? $this->text($project->currency_code) : '',
                'referensi' => $this->text($transaction->reference),
                'lawan_transaksi' => $this->text($transaction->counterparty_name),
                'rab_item_code' => $transaction->rab_item_id !== null
                    ? ($rabCodes[(int) $transaction->rab_item_id] ?? '')
                    : '',
                'keterangan' => $this->text($transaction->notes),
            ];
        }

        return $rows;
    }

    /**
     * Register termin (header invoice semua status) terurut
     * invoice_date,id. Diterima dari InvoiceService::
     * receivedAmount; sisa per ruling P-7.
     *
     * @return list<array<string, string>>
     *
     * @throws AuthorizationException Bila proyek eksplisit di luar withinReadScope aktor
     * @throws ModelNotFoundException Bila proyek eksplisit tidak ditemukan/terarsip
     */
    public function invoiceRows(User $actor, ?int $projectId = null): array
    {
        $projects = $this->readableProjects($actor, $projectId);
        $projectById = $this->projectById($projects);

        $invoices = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('project_id', $this->projectIds($projects))
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($invoices as $invoice) {
            $received = $this->money($this->invoiceService->receivedAmount((int) $invoice->id));
            $net = $this->money($invoice->net_amount);
            $project = $projectById[(int) $invoice->project_id] ?? null;

            $rows[] = [
                'nomor' => $this->text($invoice->number),
                'tanggal' => $this->toDateString($invoice->invoice_date),
                'kode_proyek' => $project !== null ? (string) $project->code : '',
                'status' => (string) $invoice->status,
                'gross' => $this->money($invoice->gross_amount),
                'retensi' => $this->money($invoice->retention_amount),
                'neto' => $net,
                'diterima' => $received,
                'sisa' => in_array($invoice->status, [Invoice::STATUS_APPROVED, Invoice::STATUS_PAID], true)
                    ? bcsub($net, $received, 2)
                    : '',
                'mata_uang' => $this->text($invoice->currency_code),
            ];
        }

        return $rows;
    }

    /**
     * Register hutang terurut payable_date,id. Nominal dari
     * computedAmount() pemilik; sisa hanya untuk
     * Open|PartiallyPaid (computed - alokasi payable_payment),
     * selain itu '0.00'.
     *
     * @return list<array<string, string>>
     *
     * @throws AuthorizationException Bila proyek eksplisit di luar withinReadScope aktor
     * @throws ModelNotFoundException Bila proyek eksplisit tidak ditemukan/terarsip
     */
    public function payableRows(User $actor, ?int $projectId = null): array
    {
        $projects = $this->readableProjects($actor, $projectId);
        $projectById = $this->projectById($projects);

        $payables = Payable::query()
            ->withoutGlobalScopes()
            ->whereIn('project_id', $this->projectIds($projects))
            ->orderBy('payable_date')
            ->orderBy('id')
            ->get();

        $poNumbers = $this->poNumbers($payables->pluck('purchase_order_id')->filter()->unique()->all());
        $supplierNames = $this->partyNames(Supplier::class, $payables->pluck('supplier_id')->filter()->unique()->all());
        $subcontractorNames = $this->partyNames(Subcontractor::class, $payables->pluck('subcontractor_id')->filter()->unique()->all());
        $paidByPayable = $this->paidByPayable($payables->pluck('id')->map(static fn ($id): int => (int) $id)->all());

        $rows = [];
        foreach ($payables as $payable) {
            $project = $projectById[(int) $payable->project_id] ?? null;
            $nominal = $this->money($payable->computedAmount());
            $rows[] = [
                'nomor_po' => $payable->purchase_order_id !== null
                    ? ($poNumbers[(int) $payable->purchase_order_id] ?? '')
                    : '',
                'tanggal' => $this->toDateString($payable->payable_date),
                'kode_proyek' => $project !== null ? (string) $project->code : '',
                'pihak' => $this->partyName($payable, $supplierNames, $subcontractorNames),
                'jenis_pihak' => $this->partyType($payable),
                'nominal' => $nominal,
                'mata_uang' => $this->text($payable->currency_code),
                'status' => (string) $payable->status,
                'sisa' => in_array($payable->status, [Payable::STATUS_OPEN, Payable::STATUS_PARTIALLY_PAID], true)
                    ? bcsub($nominal, $paidByPayable[(int) $payable->id] ?? '0.00', 2)
                    : '0.00',
            ];
        }

        return $rows;
    }

    /**
     * Baris budget-actual: item BudgetActualService::forProject
     * apa adanya, baris penutup TOTAL (kode '') dari totals, dan
     * baris OVERHEAD (kode '') dengan overhead_amount pada kolom
     * actual_amount proyek; variance baris overhead menjaga
     * identitas budget - actual = variance per baris. Semua
     * string 2dp mata uang proyek.
     *
     * @return list<array<string, string>>
     *
     * @throws AuthorizationException|ModelNotFoundException|DomainException Dari BudgetActualService (EXCHANGE_RATE_NOT_FOUND fail-closed diteruskan apa adanya)
     */
    public function budgetActualRows(int $projectId, User $actor): array
    {
        $result = $this->budgetActualService->forProject($projectId, $actor);

        $rows = [];
        foreach ($result['items'] as $item) {
            $rows[] = [
                'rab_code' => (string) ($item['rab_code'] ?? ''),
                'rab_name' => (string) ($item['rab_name'] ?? ''),
                'budget_amount' => $this->money($item['budget_amount']),
                'material_actual_amount' => $this->money($item['material_actual_amount']),
                'subcontractor_actual_amount' => $this->money($item['subcontractor_actual_amount']),
                'payroll_actual_amount' => $this->money($item['payroll_actual_amount']),
                'direct_cash_amount' => $this->money($item['direct_cash_amount']),
                'actual_amount' => $this->money($item['actual_amount']),
                'variance_amount' => $this->money($item['variance_amount']),
            ];
        }

        $rows[] = $this->budgetTotalRow($result['totals']);
        $rows[] = $this->budgetOverheadRow($result['overhead_amount']);

        return $rows;
    }

    /**
     * Baris kurva gabungan planned+actual atas union tanggal
     * terurut dari SCurveService::forProject apa adanya; tanggal
     * yang hanya ada di satu sisi ber-sisi lain ''. Deviasi
     * tidak ikut sebagai kolom (sumbernya Task 1).
     *
     * @return list<array<string, string>>
     *
     * @throws AuthorizationException|ModelNotFoundException|DomainException Dari SCurveService (EXCHANGE_RATE_NOT_FOUND fail-closed diteruskan apa adanya)
     */
    public function curveRows(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): array
    {
        $result = $this->sCurveService->forProject($projectId, $actor, $asOf);

        $plannedByDate = [];
        foreach ($result['planned'] as $point) {
            $plannedByDate[(string) $point['curve_date']] = (string) $point['cumulative_weight_percent'];
        }

        $actualByDate = [];
        foreach ($result['actual'] as $point) {
            $actualByDate[(string) $point['curve_date']] = (string) $point['cumulative_weight_percent'];
        }

        $dates = array_keys($plannedByDate + $actualByDate);
        sort($dates, SORT_STRING);

        $rows = [];
        foreach ($dates as $date) {
            $rows[] = [
                'curve_date' => $date,
                'cumulative_weight_percent_rencana' => $plannedByDate[$date] ?? '',
                'cumulative_weight_percent_aktual' => $actualByDate[$date] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * String biner PDF atas baris yang sama dengan Excel-nya
     * (satu sumber baris; tidak ada jalur hitung kedua). Heading
     * tabel diambil dari kunci baris pertama di view.
     *
     * @param  list<array<string, string>>  $rows
     */
    public function pdfForRows(string $title, array $rows): string
    {
        return Pdf::loadView('filament.reports.export-pdf', [
            'title' => $title,
            'rows' => $rows,
        ])->output();
    }

    /**
     * @param  array<string, string>  $totals
     * @return array<string, string>
     */
    private function budgetTotalRow(array $totals): array
    {
        return [
            'rab_code' => '',
            'rab_name' => 'TOTAL',
            'budget_amount' => $this->money($totals['budget_amount']),
            'material_actual_amount' => $this->money($totals['material_actual_amount']),
            'subcontractor_actual_amount' => $this->money($totals['subcontractor_actual_amount']),
            'payroll_actual_amount' => $this->money($totals['payroll_actual_amount']),
            'direct_cash_amount' => $this->money($totals['direct_cash_amount']),
            'actual_amount' => $this->money($totals['actual_amount']),
            'variance_amount' => $this->money($totals['variance_amount']),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function budgetOverheadRow(mixed $overheadAmount): array
    {
        $actual = $this->money($overheadAmount);

        return [
            'rab_code' => '',
            'rab_name' => 'OVERHEAD',
            'budget_amount' => '0.00',
            'material_actual_amount' => '0.00',
            'subcontractor_actual_amount' => '0.00',
            'payroll_actual_amount' => '0.00',
            'direct_cash_amount' => '0.00',
            'actual_amount' => $actual,
            'variance_amount' => bcsub('0.00', $actual, 2),
        ];
    }

    /**
     * Proyek terbaca aktor: eksplisit harus ada dan dalam
     * withinReadScope; null adalah populasi lenient penuh.
     *
     * @return Collection<int, Project>
     *
     * @throws AuthorizationException Bila proyek eksplisit di luar withinReadScope aktor
     * @throws ModelNotFoundException Bila proyek eksplisit tidak ditemukan/terarsip
     */
    private function readableProjects(User $actor, ?int $projectId): Collection
    {
        if ($projectId !== null) {
            $project = $this->findProject($projectId);

            if (! $this->withinReadScope($actor, $project)) {
                throw new AuthorizationException('Aktor berada di luar scope baca proyek.');
            }

            return new Collection([$project]);
        }

        $query = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->orderBy('id');

        $this->applyReadScope($query, $actor);

        return $query->get();
    }

    /**
     * Filter scope baca lenient pada query proyek (pola populasi
     * DashboardService): platform tanpa filter; terikat company
     * hanya se-company; terikat cabang hanya cabangnya atau
     * baris level company (branch null).
     *
     * @param  Builder<Project>  $query
     */
    private function applyReadScope(Builder $query, User $actor): void
    {
        if ($actor->company_id === null) {
            return;
        }

        $query->where('company_id', (int) $actor->company_id);

        if ($actor->branch_id !== null) {
            $branchId = (int) $actor->branch_id;

            $query->where(static function (Builder $query) use ($branchId): void {
                $query->whereNull('branch_id')
                    ->orWhere('branch_id', $branchId);
            });
        }
    }

    /**
     * @throws ModelNotFoundException
     */
    private function findProject(int $projectId): Project
    {
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return list<int>
     */
    private function projectIds(Collection $projects): array
    {
        return $projects->map(static fn (Project $project): int => (int) $project->id)->all();
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return array<int, Project>
     */
    private function projectById(Collection $projects): array
    {
        $byId = [];

        foreach ($projects as $project) {
            $byId[(int) $project->id] = $project;
        }

        return $byId;
    }

    /**
     * Kode RabItem tidak terarsip per id dalam satu query.
     *
     * @param  list<mixed>  $rabItemIds
     * @return array<int, string>
     */
    private function rabCodes(array $rabItemIds): array
    {
        if ($rabItemIds === []) {
            return [];
        }

        $codes = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $rabItemIds)
            ->pluck('code', 'id');

        $byId = [];
        foreach ($codes as $id => $code) {
            $byId[(int) $id] = $this->text($code);
        }

        return $byId;
    }

    /**
     * Nomor PO tidak terarsip per id dalam satu query.
     *
     * @param  list<mixed>  $purchaseOrderIds
     * @return array<int, string>
     */
    private function poNumbers(array $purchaseOrderIds): array
    {
        if ($purchaseOrderIds === []) {
            return [];
        }

        $numbers = PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $purchaseOrderIds)
            ->pluck('number', 'id');

        $byId = [];
        foreach ($numbers as $id => $number) {
            $byId[(int) $id] = $this->text($number);
        }

        return $byId;
    }

    /**
     * Nama pihak tidak terarsip per id dalam satu query; pihak
     * ekspor adalah nama supplier/subkontraktor pemilik payable.
     *
     * @param  class-string<Supplier|Subcontractor>  $partyClass
     * @param  list<mixed>  $partyIds
     * @return array<int, string>
     */
    private function partyNames(string $partyClass, array $partyIds): array
    {
        if ($partyIds === []) {
            return [];
        }

        $names = $partyClass::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $partyIds)
            ->pluck('name', 'id');

        $byId = [];
        foreach ($names as $id => $name) {
            $byId[(int) $id] = $this->text($name);
        }

        return $byId;
    }

    /**
     * @param  array<int, string>  $supplierNames
     * @param  array<int, string>  $subcontractorNames
     */
    private function partyName(Payable $payable, array $supplierNames, array $subcontractorNames): string
    {
        if ($payable->supplier_id !== null) {
            return $supplierNames[(int) $payable->supplier_id] ?? '';
        }

        if ($payable->subcontractor_id !== null) {
            return $subcontractorNames[(int) $payable->subcontractor_id] ?? '';
        }

        return '';
    }

    private function partyType(Payable $payable): string
    {
        if ($payable->supplier_id !== null) {
            return 'supplier';
        }

        if ($payable->subcontractor_id !== null) {
            return 'subcontractor';
        }

        return '';
    }

    /**
     * Σ allocation_amount kas payable_payment per payable dalam
     * satu query, bcadd 2dp di memori (definisi pemiliknya pada
     * PayableService::paidAmountForPayable).
     *
     * @param  list<int>  $payableIds
     * @return array<int, string>
     */
    private function paidByPayable(array $payableIds): array
    {
        if ($payableIds === []) {
            return [];
        }

        $allocations = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->whereIn('payable_id', $payableIds)
            ->where('category', FinancialTransaction::CATEGORY_PAYABLE_PAYMENT)
            ->whereNotNull('allocation_amount')
            ->get(['payable_id', 'allocation_amount']);

        $byPayable = [];
        foreach ($allocations as $allocation) {
            $payableId = (int) $allocation->payable_id;
            $byPayable[$payableId] = bcadd($byPayable[$payableId] ?? '0.00', $this->money($allocation->allocation_amount), 2);
        }

        return $byPayable;
    }

    /**
     * Validasi rentang tanggal ketat Y-m-d: format salah ->
     * error field masing-masing; terbalik (bila keduanya
     * terisi) -> error field date_to.
     *
     * @throws ValidationException
     */
    private function validateDateRange(?string $dateFrom, ?string $dateTo): void
    {
        $errors = [];

        if ($dateFrom !== null && ! $this->isStrictDate($dateFrom)) {
            $errors['date_from'] = ['Tanggal awal wajib format Y-m-d yang valid.'];
        }

        if ($dateTo !== null && ! $this->isStrictDate($dateTo)) {
            $errors['date_to'] = ['Tanggal akhir wajib format Y-m-d yang valid.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($dateFrom !== null && $dateTo !== null && strcmp($dateFrom, $dateTo) > 0) {
            throw ValidationException::withMessages([
                'date_to' => ['Tanggal akhir tidak boleh mendahului tanggal awal.'],
            ]);
        }
    }

    private function isStrictDate(string $value): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    private function money(mixed $value): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '0.00';
        }

        return bcadd(trim((string) $value), '0', 2);
    }

    private function text(mixed $value): string
    {
        return $value === null ? '' : (string) $value;
    }

    private function toDateString(mixed $value): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr(trim((string) $value), 0, 10);
    }
}
