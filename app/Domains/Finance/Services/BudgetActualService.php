<?php

namespace App\Domains\Finance\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\StockMovement;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Lensa baca budget vs actual per RabItem beserta overhead
 * level proyek (Task 8 Tahap 7). READ-ONLY MURNI: service ini
 * tidak pernah menulis model apa pun; seluruh angka diturunkan
 * dari ledger pemiliknya pada saat dibaca.
 *
 * Komposisi actual per item dikunci anti-dobel (Global
 * Constraints): (1) material terpakai = Σ computedTotal()
 * StockMovement type `out` ber-rab_item_id (valuasi rata-rata
 * penerimaan pemiliknya); (2) sertifikasi subkon = Σ
 * computedAmount() Payable ber-subcontractor_id pada item itu;
 * (3) upah terikat item = Σ PayrollEntry.amount ber-rab_item_id;
 * (4) kas manual direct_cost arah keluar ber-rab_item_id = Σ
 * amount_project_currency tersimpan. Payable supplier
 * dikecualikan (sudah terwakili pada material terpakai), dan
 * semua kas penyelesaian (payable_payment/payroll_payment/
 * termin_receipt/retention_release) tidak pernah masuk
 * komponen mana pun — termasuk yang rab_item_id-nya terisi
 * sebagai jejak alokasi — karena filter kategori komponen kas
 * eksplisit hanya `direct_cost`.
 *
 * Konversi per baris sumber: komponen 1-3 dikonversi ke mata
 * uang proyek pada TANGGAL komponennya (movement_date material,
 * payable_date subkon, period_end payroll) lewat
 * CurrencyService::snapshotRate dengan companyId proyek;
 * budget item memakai tanggal approved_at revisi itemnya.
 * Rate snapshot null -> DomainException
 * EXCHANGE_RATE_NOT_FOUND fail-closed, tanpa toleransi.
 * Komponen direct_cost dan overhead memakai
 * amount_project_currency tersimpan tanpa konversi ulang.
 *
 * Budget per item = RabItem::computedAmount() item revisi
 * Approved berjalan proyek (terbaru); forProject hanya
 * memuat item revisi itu terurut RabItem.id naik, dan tanpa
 * revisi Approved `items` kosong dengan seluruh total '0.00'
 * (overhead proyek tetap dihitung sebagai agregat proyek,
 * tanpa budget item dan tanpa alokasi per item). Proyek
 * Closed tetap terbaca sebagai histori: tidak ada
 * pemeriksaan Closed/periode pada jalur baca.
 */
class BudgetActualService
{
    use ChecksCompanyBranch;

    public function __construct(
        private readonly CurrencyService $currencyService,
    ) {}

    /**
     * Budget vs actual seluruh item revisi Approved berjalan
     * satu proyek, plus overhead level proyek.
     *
     * @return array{project_id: int, currency_code: string, rab_revision_id: int|null, items: list<array<string, mixed>>, totals: array<string, string>, overhead_amount: string}
     *
     * @throws AuthorizationException Bila aktor di luar withinReadScope proyek
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND Bila rate snapshot komponen tidak ada pada tanggal komponennya
     * @throws ModelNotFoundException Bila proyek tidak ditemukan/terarsip
     */
    public function forProject(int $projectId, User $actor): array
    {
        $project = $this->findProject($projectId);
        $this->assertWithinReadScope($actor, $project);

        $projectCurrency = $this->resolveCurrency($project->currency_code, 'IDR');
        $companyId = $project->company_id !== null ? (int) $project->company_id : null;
        $overheadAmount = $this->overheadAmount($project);

        $revision = RabRevision::query()
            ->where('project_id', (int) $project->id)
            ->where('status', RabRevision::STATUS_APPROVED)
            ->orderByDesc('approved_at')
            ->orderByDesc('id')
            ->first();

        if ($revision === null) {
            return [
                'project_id' => (int) $project->id,
                'currency_code' => $projectCurrency,
                'rab_revision_id' => null,
                'items' => [],
                'totals' => $this->zeroTotals(),
                'overhead_amount' => $overheadAmount,
            ];
        }

        $items = RabItem::query()
            ->where('rab_revision_id', (int) $revision->id)
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($items as $item) {
            $rows[] = $this->rowForItem($item, $revision, $projectCurrency, $companyId);
        }

        return [
            'project_id' => (int) $project->id,
            'currency_code' => $projectCurrency,
            'rab_revision_id' => (int) $revision->id,
            'items' => $rows,
            'totals' => $this->totals($rows),
            'overhead_amount' => $overheadAmount,
        ];
    }

    /**
     * Satu baris budget vs actual untuk satu RabItem; actual
     * selalu dihitung dari komponen item itu, budget adalah
     * computedAmount() item dikonversi pada approved_at
     * revisi induknya.
     *
     * @return array{rab_item_id: int, rab_code: string, rab_name: string, budget_amount: string, material_actual_amount: string, subcontractor_actual_amount: string, payroll_actual_amount: string, direct_cash_amount: string, actual_amount: string, variance_amount: string}
     *
     * @throws AuthorizationException Bila aktor di luar withinReadScope proyek pemilik item
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND Bila rate snapshot komponen tidak ada pada tanggal komponennya
     * @throws ModelNotFoundException Bila proyek pemilik item tidak ditemukan/terarsip
     */
    public function forRabItem(RabItem $item, User $actor): array
    {
        $project = $this->findProject((int) $item->project_id);
        $this->assertWithinReadScope($actor, $project);

        $projectCurrency = $this->resolveCurrency($project->currency_code, 'IDR');
        $companyId = $project->company_id !== null ? (int) $project->company_id : null;
        $revision = $item->rabRevision()->first();

        return $this->rowForItem($item, $revision, $projectCurrency, $companyId);
    }

    /**
     * Overhead proyek: Σ amount_project_currency transaksi
     * proyek berkategori overhead (arah keluar oleh konstruksi
     * kategori; kategori overhead tidak pernah ber-rab_item_id).
     *
     * @throws AuthorizationException Bila aktor di luar withinReadScope proyek
     * @throws ModelNotFoundException Bila proyek tidak ditemukan/terarsip
     */
    public function overheadForProject(int $projectId, User $actor): string
    {
        $project = $this->findProject($projectId);
        $this->assertWithinReadScope($actor, $project);

        return $this->overheadAmount($project);
    }

    /**
     * @return array{rab_item_id: int, rab_code: string, rab_name: string, budget_amount: string, material_actual_amount: string, subcontractor_actual_amount: string, payroll_actual_amount: string, direct_cash_amount: string, actual_amount: string, variance_amount: string}
     */
    private function rowForItem(
        RabItem $item,
        ?RabRevision $revision,
        string $projectCurrency,
        ?int $companyId,
    ): array {
        $budgetAmount = $this->convertedAmount(
            $item->computedAmount(),
            $this->resolveCurrency($item->currency_code, $projectCurrency),
            $projectCurrency,
            $this->toDateImmutable($revision?->approved_at),
            $companyId,
        );
        $materialAmount = $this->materialActualAmount($item, $projectCurrency, $companyId);
        $subcontractorAmount = $this->subcontractorActualAmount($item, $projectCurrency, $companyId);
        $payrollAmount = $this->payrollActualAmount($item, $projectCurrency, $companyId);
        $directCashAmount = $this->directCashAmount((int) $item->id);

        $actualAmount = bcadd(bcadd(bcadd(
            $materialAmount,
            $subcontractorAmount,
            2,
        ), $payrollAmount, 2), $directCashAmount, 2);

        return [
            'rab_item_id' => (int) $item->id,
            'rab_code' => (string) ($item->code ?? ''),
            'rab_name' => (string) ($item->name ?? ''),
            'budget_amount' => $budgetAmount,
            'material_actual_amount' => $materialAmount,
            'subcontractor_actual_amount' => $subcontractorAmount,
            'payroll_actual_amount' => $payrollAmount,
            'direct_cash_amount' => $directCashAmount,
            'actual_amount' => $actualAmount,
            'variance_amount' => bcsub($budgetAmount, $actualAmount, 2),
        ];
    }

    /**
     * Material terpakai: hanya StockMovement type `out`
     * ber-rab_item_id item ini (movement in/adjustment tidak
     * dihitung), dikonversi per baris pada movement_date.
     */
    private function materialActualAmount(RabItem $item, string $projectCurrency, ?int $companyId): string
    {
        $total = '0.00';

        $movements = StockMovement::query()
            ->where('type', StockMovement::TYPE_OUT)
            ->where('rab_item_id', (int) $item->id)
            ->get();

        foreach ($movements as $movement) {
            $total = bcadd($total, $this->convertedAmount(
                $movement->computedTotal(),
                $this->resolveCurrency($movement->currency_code, $projectCurrency),
                $projectCurrency,
                $this->toDateImmutable($movement->movement_date),
                $companyId,
            ), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Sertifikasi subkon: hanya Payable ber-subcontractor_id
     * terisi pada item ini (supplier dikecualikan), dikonversi
     * per baris pada payable_date.
     */
    private function subcontractorActualAmount(RabItem $item, string $projectCurrency, ?int $companyId): string
    {
        $total = '0.00';

        $payables = Payable::query()
            ->where('rab_item_id', (int) $item->id)
            ->whereNotNull('subcontractor_id')
            ->get();

        foreach ($payables as $payable) {
            $total = bcadd($total, $this->convertedAmount(
                $payable->computedAmount(),
                $this->resolveCurrency($payable->currency_code, $projectCurrency),
                $projectCurrency,
                $this->toDateImmutable($payable->payable_date),
                $companyId,
            ), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Upah terikat item: hanya PayrollEntry ber-rab_item_id
     * sama dengan item ini, dikonversi per baris pada
     * period_end.
     */
    private function payrollActualAmount(RabItem $item, string $projectCurrency, ?int $companyId): string
    {
        $total = '0.00';

        $entries = PayrollEntry::query()
            ->where('rab_item_id', (int) $item->id)
            ->get();

        foreach ($entries as $entry) {
            $total = bcadd($total, $this->convertedAmount(
                (string) ($entry->amount ?? '0'),
                $this->resolveCurrency($entry->currency_code, $projectCurrency),
                $projectCurrency,
                $this->toDateImmutable($entry->period_end),
                $companyId,
            ), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Kas manual direct_cost arah keluar ber-rab_item_id item
     * ini: Σ amount_project_currency tersimpan tanpa konversi
     * ulang. Filter kategori eksplisit membuat semua kas
     * penyelesaian (payable_payment/payroll_payment/
     * termin_receipt/retention_release) tidak pernah masuk.
     */
    private function directCashAmount(int $rabItemId): string
    {
        $total = '0.00';

        $transactions = FinancialTransaction::query()
            ->where('direction', FinancialTransaction::DIRECTION_OUT)
            ->where('category', FinancialTransaction::CATEGORY_DIRECT_COST)
            ->where('rab_item_id', $rabItemId)
            ->get();

        foreach ($transactions as $transaction) {
            $total = bcadd($total, (string) ($transaction->amount_project_currency ?? '0'), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Overhead proyek read-only: Σ amount_project_currency
     * transaksi proyek berkategori overhead.
     */
    private function overheadAmount(Project $project): string
    {
        $total = '0.00';

        $transactions = FinancialTransaction::query()
            ->where('project_id', (int) $project->id)
            ->where('category', FinancialTransaction::CATEGORY_OVERHEAD)
            ->get();

        foreach ($transactions as $transaction) {
            $total = bcadd($total, (string) ($transaction->amount_project_currency ?? '0'), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Konversi per baris sumber ke mata uang proyek:
     * bcmul(nominal, snapshotRate(sumber, proyek, tanggal
     * sumber, companyId), 2). Mata uang sama selalu 1.000000
     * tanpa tanggal (semantik CurrencyService::snapshotRate);
     * tanggal sumber null pada mata uang berbeda atau rate
     * hilang -> EXCHANGE_RATE_NOT_FOUND fail-closed.
     *
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND
     */
    private function convertedAmount(
        string $amount,
        string $fromCurrency,
        string $toCurrency,
        ?DateTimeImmutable $at,
        ?int $companyId,
    ): string {
        if ($fromCurrency === $toCurrency) {
            return bcadd($amount, '0', 2);
        }

        if ($at === null) {
            throw new DomainException('EXCHANGE_RATE_NOT_FOUND');
        }

        $rate = $this->currencyService->snapshotRate($fromCurrency, $toCurrency, $at, $companyId);

        if ($rate === null) {
            throw new DomainException('EXCHANGE_RATE_NOT_FOUND');
        }

        return bcmul($amount, $rate, 2);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function totals(array $rows): array
    {
        $totals = $this->zeroTotals();

        foreach ($rows as $row) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] = bcadd($totals[$key], (string) $row[$key], 2);
            }
        }

        return $totals;
    }

    /**
     * @return array<string, string>
     */
    private function zeroTotals(): array
    {
        return [
            'budget_amount' => '0.00',
            'material_actual_amount' => '0.00',
            'subcontractor_actual_amount' => '0.00',
            'payroll_actual_amount' => '0.00',
            'direct_cash_amount' => '0.00',
            'actual_amount' => '0.00',
            'variance_amount' => '0.00',
        ];
    }

    /**
     * Proyek tanpa global scope trashed (SoftDeletes scope
     * menecualikan arsip): tidak ditemukan/terarsip ->
     * ModelNotFoundException.
     *
     * @throws ModelNotFoundException
     */
    private function findProject(int $projectId): Project
    {
        return Project::query()->findOrFail($projectId);
    }

    /**
     * @throws AuthorizationException Bila aktor di luar withinReadScope proyek
     */
    private function assertWithinReadScope(User $actor, Project $project): void
    {
        if (! $this->withinReadScope($actor, $project)) {
            throw new AuthorizationException('Aktor berada di luar scope baca proyek.');
        }
    }

    /**
     * Normalisasi kode mata uang (trim + upper); kosong jatuh
     * ke mata uang proyek (pola resolveCurrencyCode
     * FinancialTransactionService).
     */
    private function resolveCurrency(mixed $value, string $fallback): string
    {
        $currency = strtoupper(trim((string) ($value ?? '')));

        return $currency !== '' ? $currency : strtoupper(trim($fallback));
    }

    /**
     * Nilai tanggal model (cast date/datetime) menjadi
     * DateTimeImmutable untuk snapshotRate; null selain itu
     * (kolom tanggal komponen selalu terisi pada baris sah).
     */
    private function toDateImmutable(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (is_string($value) && trim($value) !== '') {
            return new DateTimeImmutable(trim($value));
        }

        return null;
    }
}
