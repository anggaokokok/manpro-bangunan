<?php

namespace App\Domains\Reports\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Models\Payable;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard direksi (Task 2 Tahap 8): kartu ringkasan dan tabel
 * proyek perlu perhatian sebagai permukaan baca READ-ONLY MURNI
 * di atas data operasional pemiliknya.
 *
 * Populasi proyek = proyek terbaca aktor (semantik lenient
 * withinReadScope: platform tanpa filter; terikat company hanya
 * se-company, branch null se-company selalu terbaca; aktor tanpa
 * cabang melihat semua cabang se-company) berstatus Active saja.
 * Proyek Closed tidak masuk populasi dashboard.
 *
 * Seluruh angka adalah turunan service/model pemilik apa adanya:
 * nilai kontrak = Σ Contract::currentValue(); piutang mengikuti
 * semantik InvoiceService::outstandingByCurrency (hanya Approved,
 * net − Σ allocation_amount termin_receipt); hutang mengikuti
 * PayableService::outstandingByCurrency (Open|PartiallyPaid,
 * computedAmount − Σ allocation_amount payable_payment); deviasi
 * tabel perhatian dari SCurveService::forProject. Agregat uang
 * dihitung dengan SATU query berkelompok per kartu (subquery
 * alokasi FinancialTransaction per target di SQL), bukan loop
 * service outstanding per baris; penggabungan bcmath di memori
 * dari hasil query berkelompok itu. Sisa per baris <= 0 tidak
 * pernah menyumbang negatif (diperlakukan 0 / dilewati, pola
 * guard payable existing). EXCHANGE_RATE_NOT_FOUND dari
 * SCurveService/BudgetActualService komponen DIPROPAGASIKAN
 * fail-closed oleh attentionProjects (ruling P5) — tidak ditelan
 * menjadi angka nol atau skip per proyek.
 */
class DashboardService
{
    public function __construct(
        private readonly SCurveService $sCurveService,
    ) {}

    /**
     * Kartu ringkasan direksi pada tanggal acuan.
     *
     * @return array{as_of: string, active_project_count: int, contract_value_by_currency: array<string, string>, cash_in_current_month_by_currency: array<string, string>, receivable_by_currency: array<string, string>, payable_by_currency: array<string, string>, pending_approval_count: int}
     */
    public function summary(User $actor, ?DateTimeImmutable $asOf = null): array
    {
        $asOfDate = $asOf !== null ? $asOf->format('Y-m-d') : now()->toDateString();
        $projects = $this->populationProjects($actor);
        $projectIds = $projects->map(static fn (Project $project): int => (int) $project->id)->all();

        return [
            'as_of' => $asOfDate,
            'active_project_count' => $projects->count(),
            'contract_value_by_currency' => $this->contractValueByCurrency($projectIds),
            'cash_in_current_month_by_currency' => $this->cashInMonthByCurrency($projectIds, $asOfDate),
            'receivable_by_currency' => $this->receivableByCurrency($projectIds),
            'payable_by_currency' => $this->payableByCurrency($projectIds),
            'pending_approval_count' => $this->pendingApprovalCount($actor),
        ];
    }

    /**
     * Satu baris per proyek populasi terurut deviasi jadwal paling
     * tertinggal dulu; proyek tanpa revisi Approved berjalan
     * (schedule_variance_percent null) paling akhir, lalu kode
     * proyek naik.
     *
     * @return list<array{project_id: int, project_code: string, project_name: string, currency_code: string, schedule_variance_percent: ?string, cost_variance_amount: string, actual_cumulative_percent: string, last_invoice_number: ?string, last_invoice_date: ?string, pending_approval_count: int, end_date: ?string}>
     *
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND dari SCurveService komponen (fail-closed, ruling P5)
     */
    public function attentionProjects(User $actor, ?DateTimeImmutable $asOf = null): array
    {
        $projects = $this->populationProjects($actor);
        $projectIds = $projects->map(static fn (Project $project): int => (int) $project->id)->all();
        $lastInvoiceByProject = $this->lastInvoiceByProject($projectIds);
        $pendingByProject = $this->pendingByProject($actor, $projectIds);

        $rows = [];
        foreach ($projects as $project) {
            $curve = $this->sCurveService->forProject((int) $project->id, $actor, $asOf);
            $lastInvoice = $lastInvoiceByProject[(int) $project->id] ?? null;

            $rows[] = [
                'project_id' => (int) $project->id,
                'project_code' => (string) $project->code,
                'project_name' => (string) $project->name,
                'currency_code' => (string) $curve['currency_code'],
                'schedule_variance_percent' => $curve['rab_revision_id'] === null
                    ? null
                    : bcadd((string) $curve['deviation']['schedule_variance_percent'], '0', 4),
                'cost_variance_amount' => bcadd((string) $curve['deviation']['cost_variance_amount'], '0', 2),
                'actual_cumulative_percent' => bcadd((string) $curve['deviation']['actual_cumulative_percent'], '0', 4),
                'last_invoice_number' => $lastInvoice['number'] ?? null,
                'last_invoice_date' => $lastInvoice['date'] ?? null,
                'pending_approval_count' => $pendingByProject[(int) $project->id] ?? 0,
                'end_date' => $project->end_date?->format('Y-m-d'),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['schedule_variance_percent'] === null && $b['schedule_variance_percent'] !== null) {
                return 1;
            }

            if ($a['schedule_variance_percent'] !== null && $b['schedule_variance_percent'] === null) {
                return -1;
            }

            if ($a['schedule_variance_percent'] !== null && $b['schedule_variance_percent'] !== null) {
                $comparison = bccomp($a['schedule_variance_percent'], $b['schedule_variance_percent'], 4);

                if ($comparison !== 0) {
                    return $comparison;
                }
            }

            $byCode = strcmp($a['project_code'], $b['project_code']);

            return $byCode !== 0 ? $byCode : ($a['project_id'] <=> $b['project_id']);
        });

        return $rows;
    }

    /**
     * Populasi dashboard: proyek Active dalam scope baca lenient
     * aktor (pola BudgetActualPage::projectOptions).
     *
     * @return Collection<int, Project>
     */
    private function populationProjects(User $actor): Collection
    {
        $query = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('status', Project::STATUS_ACTIVE);

        $this->applyReadScope($query, $actor);

        return $query->orderBy('code')->orderBy('id')->get();
    }

    /**
     * Filter scope baca lenient pada query satu tabel (kolom
     * company_id/branch_id tanpa kualifikasi): platform tanpa
     * filter; terikat company hanya se-company; terikat cabang
     * hanya baris cabangnya atau baris level company.
     *
     * @param  Builder<Project|ApprovalRequest>  $query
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
     * Σ currentValue() kontrak proyek populasi per mata uang
     * kontrak, bcadd 2dp, key terurut.
     *
     * @param  list<int>  $projectIds
     * @return array<string, string>
     */
    private function contractValueByCurrency(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $contracts = Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('project_id', $projectIds)
            ->orderBy('currency_code')
            ->orderBy('id')
            ->get();

        $totals = [];
        foreach ($contracts as $contract) {
            $currency = $this->normalizeCurrency((string) $contract->currency_code);
            $totals[$currency] = bcadd($totals[$currency] ?? '0.00', bcadd($contract->currentValue(), '0', 2), 2);
        }

        ksort($totals);

        return $totals;
    }

    /**
     * Σ amount_project_currency transaksi direction='in' pada
     * bulan tanggal acuan per mata uang proyek pemilik transaksi.
     *
     * @param  list<int>  $projectIds
     * @return array<string, string>
     */
    private function cashInMonthByCurrency(array $projectIds, string $asOfDate): array
    {
        if ($projectIds === []) {
            return [];
        }

        $monthStart = substr($asOfDate, 0, 8).'01';
        $nextMonth = (new DateTimeImmutable($monthStart))->modify('+1 month')->format('Y-m-d');

        $rows = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->join('projects', 'projects.id', '=', 'financial_transactions.project_id')
            ->whereIn('financial_transactions.project_id', $projectIds)
            ->where('financial_transactions.direction', FinancialTransaction::DIRECTION_IN)
            ->where('financial_transactions.transaction_date', '>=', $monthStart)
            ->where('financial_transactions.transaction_date', '<', $nextMonth)
            ->select([
                'financial_transactions.amount_project_currency',
                DB::raw('projects.currency_code AS project_currency_code'),
            ])
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $currency = $this->normalizeCurrency((string) $row->project_currency_code);
            $totals[$currency] = bcadd($totals[$currency] ?? '0.00', bcadd((string) $row->amount_project_currency, '0', 2), 2);
        }

        ksort($totals);

        return $totals;
    }

    /**
     * Piutang populasi dalam SATU query berkelompok: sisa per
     * invoice Approved = net_amount − subquery Σ allocation kas
     * termin_receipt; sisa <= 0 dilewati (tidak menyumbang negatif).
     *
     * @param  list<int>  $projectIds
     * @return array<string, string>
     */
    private function receivableByCurrency(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $rows = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('project_id', $projectIds)
            ->where('status', Invoice::STATUS_APPROVED)
            ->orderBy('id')
            ->select([
                'currency_code',
                'net_amount',
                DB::raw("COALESCE((SELECT SUM(ft.allocation_amount) FROM financial_transactions ft WHERE ft.invoice_id = invoices.id AND ft.category = '".FinancialTransaction::CATEGORY_TERMIN_RECEIPT."' AND ft.allocation_amount IS NOT NULL), 0) AS received_total"),
            ])
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $remaining = bcsub(
                bcadd((string) $row->net_amount, '0', 2),
                bcadd((string) ($row->received_total ?? '0'), '0', 2),
                2,
            );

            if (bccomp($remaining, '0', 2) <= 0) {
                continue;
            }

            $currency = $this->normalizeCurrency((string) $row->currency_code);
            $totals[$currency] = bcadd($totals[$currency] ?? '0.00', $remaining, 2);
        }

        ksort($totals);

        return $totals;
    }

    /**
     * Hutang populasi dalam SATU query berkelompok: sisa per
     * payable Open|PartiallyPaid = quantity × unit_price (pola
     * computedAmount) − subquery Σ allocation kas payable_payment;
     * sisa <= 0 dilewati seperti guard payable existing.
     *
     * @param  list<int>  $projectIds
     * @return array<string, string>
     */
    private function payableByCurrency(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $rows = Payable::query()
            ->withoutGlobalScopes()
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', [Payable::STATUS_OPEN, Payable::STATUS_PARTIALLY_PAID])
            ->orderBy('id')
            ->select([
                'currency_code',
                'quantity',
                'unit_price',
                DB::raw("COALESCE((SELECT SUM(ft.allocation_amount) FROM financial_transactions ft WHERE ft.payable_id = payables.id AND ft.category = '".FinancialTransaction::CATEGORY_PAYABLE_PAYMENT."' AND ft.allocation_amount IS NOT NULL), 0) AS paid_total"),
            ])
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $computed = bcmul(
                bcadd((string) $row->quantity, '0', 4),
                bcadd((string) $row->unit_price, '0', 2),
                2,
            );
            $remaining = bcsub($computed, bcadd((string) ($row->paid_total ?? '0'), '0', 2), 2);

            if (bccomp($remaining, '0', 2) <= 0) {
                continue;
            }

            $currency = $this->normalizeCurrency((string) $row->currency_code);
            $totals[$currency] = bcadd($totals[$currency] ?? '0.00', $remaining, 2);
        }

        ksort($totals);

        return $totals;
    }

    /**
     * Count ApprovalRequest Pending dalam scope baca aktor,
     * dihitung sekali pada tabelnya sendiri.
     */
    private function pendingApprovalCount(User $actor): int
    {
        $query = ApprovalRequest::query()
            ->withoutGlobalScopes()
            ->where('status', ApprovalRequest::STATUS_PENDING);

        $this->applyReadScope($query, $actor);

        return (int) $query->count();
    }

    /**
     * Termin terakhir per proyek: invoice Approved|Paid urut
     * invoice_date desc, id desc pertama — satu query untuk
     * seluruh populasi, baris pertama per proyek menang.
     *
     * @param  list<int>  $projectIds
     * @return array<int, array{number: ?string, date: ?string}>
     */
    private function lastInvoiceByProject(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $invoices = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('project_id', $projectIds)
            ->whereIn('status', [Invoice::STATUS_APPROVED, Invoice::STATUS_PAID])
            ->orderBy('project_id')
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->get(['id', 'project_id', 'number', 'invoice_date']);

        $byProject = [];
        foreach ($invoices as $invoice) {
            $projectId = (int) $invoice->project_id;

            if (isset($byProject[$projectId])) {
                continue;
            }

            $byProject[$projectId] = [
                'number' => $invoice->number !== null ? (string) $invoice->number : null,
                'date' => $this->toDateString($invoice->invoice_date),
            ];
        }

        return $byProject;
    }

    /**
     * Pending per proyek populasi: request Pending dalam scope
     * aktor dimuat sekali, lalu proyek subjek diresolusi
     * berkelompok per tipe subjek terverifikasi (satu query
     * whereIn per tipe, bukan per request). Subjek tanpa proyek
     * dan tipe tak dikenal tidak terhitung ke proyek mana pun.
     *
     * @param  list<int>  $projectIds
     * @return array<int, int>
     */
    private function pendingByProject(User $actor, array $projectIds): array
    {
        $counts = array_fill_keys($projectIds, 0);

        if ($projectIds === []) {
            return $counts;
        }

        $query = ApprovalRequest::query()
            ->withoutGlobalScopes()
            ->where('status', ApprovalRequest::STATUS_PENDING);

        $this->applyReadScope($query, $actor);

        $requests = $query->get(['subject_type', 'subject_id']);
        $knownTypes = [
            RabRevision::class => RabRevision::class,
            Invoice::class => Invoice::class,
            OpnamePeriod::class => OpnamePeriod::class,
            MaterialApproval::class => MaterialApproval::class,
            DocumentAttachment::class => DocumentAttachment::class,
        ];

        $subjectIdsByType = [];
        foreach ($requests as $request) {
            $subjectType = (string) $request->subject_type;

            if (! isset($knownTypes[$subjectType])) {
                continue;
            }

            $subjectIdsByType[$subjectType][(int) $request->subject_id] = true;
        }

        $projectByTypeAndId = [];
        foreach ($subjectIdsByType as $subjectType => $subjectIds) {
            $projectByTypeAndId[$subjectType] = $this->projectIdBySubjectId(
                $knownTypes[$subjectType],
                array_keys($subjectIds),
            );
        }

        foreach ($requests as $request) {
            $subjectType = (string) $request->subject_type;
            $projectId = $projectByTypeAndId[$subjectType][(int) $request->subject_id] ?? null;

            if ($projectId !== null && array_key_exists($projectId, $counts)) {
                $counts[$projectId]++;
            }
        }

        return $counts;
    }

    /**
     * Peta id subjek => project_id untuk satu tipe subjek dalam
     * satu query whereIn (subjek terarsip tidak terhitung).
     *
     * @param  class-string  $subjectClass
     * @param  list<int>  $subjectIds
     * @return array<int, ?int>
     */
    private function projectIdBySubjectId(string $subjectClass, array $subjectIds): array
    {
        $query = $subjectClass::query()->withoutGlobalScopes();

        if (in_array(SoftDeletes::class, class_uses_recursive($subjectClass), true)) {
            $query->whereNull('deleted_at');
        }

        $byId = [];
        foreach ($query->whereIn('id', $subjectIds)->get(['id', 'project_id']) as $subject) {
            $byId[(int) $subject->id] = $subject->project_id !== null ? (int) $subject->project_id : null;
        }

        return $byId;
    }

    private function normalizeCurrency(string $currency): string
    {
        return strtoupper(trim($currency));
    }

    private function toDateString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr(trim((string) $value), 0, 10);
    }
}
