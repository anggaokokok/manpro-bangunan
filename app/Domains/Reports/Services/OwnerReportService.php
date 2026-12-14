<?php

namespace App\Domains\Reports\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Laporan owner satu proyek (Task 3 Tahap 8): permukaan baca
 * READ-ONLY MURNI untuk owner — progres/deviasi, budget-actual,
 * daftar termin diterima, dan retensi tertahan/dilepas/sisa —
 * serta render PDF resmi dari data yang sama.
 *
 * Seluruh angka adalah turunan service pemilik apa adanya dan
 * tidak dihitung ulang definisinya di domain ini:
 *   - gerbang baca, scope lenient, proyek Closed terbaca, dan
 *     urutan error mengikuti SCurveService::forProject yang
 *     dipanggil PALING PERTAMA (satu gerbang baca);
 *   - budget_actual_totals = totals BudgetActualService::
 *     forProject apa adanya;
 *   - received_amount per invoice = InvoiceService::
 *     receivedAmount(owner);
 *   - schedule_variance_percent dipetakan null khusus bila
 *     rab_revision_id null (mapping Task 2; SCurveService
 *     sendiri selalu string).
 *
 * invoices hanya berstatus Approved|Paid dengan
 * invoice_date <= asOf, terurut invoice_date,id. Termin
 * diterima = Σ received_amount baris itu. Retensi held = Σ
 * retention_amount baris itu (definisi tertahan Tahap 7:
 * hanya Approved|Paid); released = Σ amount_project_currency
 * transaksi retention_release proyek dengan
 * transaction_date <= asOf; outstanding = held - released
 * (bcsub 2dp, TIDAK pernah di-clamp: data cacat yang
 * menghasilkan negatif ditampilkan apa adanya).
 *
 * EXCHANGE_RATE_NOT_FOUND dari komponen kurva/budget
 * diteruskan fail-closed dari SCurveService sebelum baris
 * invoice/retensi apa pun disusun — halaman menampilkan
 * pesan error dan PDF tidak pernah lahir dari angka parsial.
 */
class OwnerReportService
{
    public function __construct(
        private readonly SCurveService $sCurveService,
        private readonly BudgetActualService $budgetActualService,
        private readonly InvoiceService $invoiceService,
    ) {}

    /**
     * Laporan owner satu proyek pada tanggal acuan (default
     * hari ini, pola SCurveService existing).
     *
     * @return array{project_id: int, project_code: string, project_name: string, client_name: ?string, currency_code: string, as_of: string, rab_revision_id: ?int, actual_cumulative_percent: string, planned_cumulative_percent: string, schedule_variance_percent: ?string, cost_variance_amount: string, budget_actual_totals: array<string, string>, invoices: list<array{invoice_number: ?string, invoice_date: string, status: string, gross_amount: string, retention_amount: string, net_amount: string, received_amount: string}>, termin_received_total: string, retention_held_amount: string, retention_released_amount: string, retention_outstanding_amount: string}
     *
     * @throws AuthorizationException Bila aktor di luar withinReadScope proyek (dari SCurveService)
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND Bila rate snapshot komponen budget-actual tidak ada (dari SCurveService, fail-closed)
     * @throws ModelNotFoundException Bila proyek tidak ditemukan/terarsip
     */
    public function forProject(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): array
    {
        // Gerbang baca tunggal: SCurveService dipanggil paling
        // pertama sehingga scope/Closed/order error mengikuti
        // service pemilik kurva itu.
        $curve = $this->sCurveService->forProject($projectId, $actor, $asOf);
        $asOfDate = (string) $curve['as_of'];
        $rabRevisionId = $curve['rab_revision_id'] !== null ? (int) $curve['rab_revision_id'] : null;
        $project = $this->findProject($projectId);
        $budgetActual = $this->budgetActualService->forProject($projectId, $actor);
        [$invoices, $terminReceivedTotal, $retentionHeld] = $this->invoiceRows($projectId, $asOfDate);
        $retentionReleased = $this->retentionReleasedAmount($projectId, $asOfDate);

        return [
            'project_id' => (int) $project->id,
            'project_code' => (string) $project->code,
            'project_name' => (string) $project->name,
            'client_name' => $this->clientName($project),
            'currency_code' => (string) $curve['currency_code'],
            'as_of' => $asOfDate,
            'rab_revision_id' => $rabRevisionId,
            'actual_cumulative_percent' => bcadd((string) $curve['deviation']['actual_cumulative_percent'], '0', 4),
            'planned_cumulative_percent' => bcadd((string) $curve['deviation']['planned_cumulative_percent'], '0', 4),
            'schedule_variance_percent' => $rabRevisionId === null
                ? null
                : bcadd((string) $curve['deviation']['schedule_variance_percent'], '0', 4),
            'cost_variance_amount' => bcadd((string) $curve['deviation']['cost_variance_amount'], '0', 2),
            'budget_actual_totals' => $budgetActual['totals'],
            'invoices' => $invoices,
            'termin_received_total' => bcadd($terminReceivedTotal, '0', 2),
            'retention_held_amount' => bcadd($retentionHeld, '0', 2),
            'retention_released_amount' => bcadd($retentionReleased, '0', 2),
            'retention_outstanding_amount' => bcsub($retentionHeld, $retentionReleased, 2),
        ];
    }

    /**
     * String biner PDF resmi laporan dari view PDF atas hasil
     * forProject yang sama (satu sumber angka). Tidak menulis
     * file dan tidak mengalokasi nomor apa pun; kegagalan rate
     * diteruskan dari forProject sebelum render.
     *
     * @throws AuthorizationException|DomainException|ModelNotFoundException Dari forProject
     */
    public function pdfForProject(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): string
    {
        return Pdf::loadView('filament.reports.owner-report-pdf', [
            'report' => $this->forProject($projectId, $actor, $asOf),
        ])->output();
    }

    /**
     * Baris termin Approved|Paid s.d. tanggal acuan terurut
     * invoice_date,id beserta total diterima dan retensi
     * tertahan baris-baris itu; received_amount per baris dari
     * InvoiceService::receivedAmount pemiliknya.
     *
     * @return array{list<array{invoice_number: ?string, invoice_date: string, status: string, gross_amount: string, retention_amount: string, net_amount: string, received_amount: string}>, string, string}
     */
    private function invoiceRows(int $projectId, string $asOfDate): array
    {
        $invoices = Invoice::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->whereIn('status', [Invoice::STATUS_APPROVED, Invoice::STATUS_PAID])
            ->whereDate('invoice_date', '<=', $asOfDate)
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get();

        $rows = [];
        $terminReceivedTotal = '0.00';
        $retentionHeld = '0.00';

        foreach ($invoices as $invoice) {
            $received = $this->invoiceService->receivedAmount((int) $invoice->id);
            $retention = $this->money($invoice->retention_amount);

            $rows[] = [
                'invoice_number' => $invoice->number !== null ? (string) $invoice->number : null,
                'invoice_date' => $this->toDateString($invoice->invoice_date),
                'status' => (string) $invoice->status,
                'gross_amount' => $this->money($invoice->gross_amount),
                'retention_amount' => $retention,
                'net_amount' => $this->money($invoice->net_amount),
                'received_amount' => bcadd($received, '0', 2),
            ];
            $terminReceivedTotal = bcadd($terminReceivedTotal, $received, 2);
            $retentionHeld = bcadd($retentionHeld, $retention, 2);
        }

        return [$rows, $terminReceivedTotal, $retentionHeld];
    }

    /**
     * Σ amount_project_currency pelepasan retensi proyek
     * s.d. tanggal acuan (kategori retention_release pemilik
     * Tahap 7; tidak ada filter arah tambahan di luar brief).
     */
    private function retentionReleasedAmount(int $projectId, string $asOfDate): string
    {
        $amounts = FinancialTransaction::query()
            ->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('category', FinancialTransaction::CATEGORY_RETENTION_RELEASE)
            ->whereDate('transaction_date', '<=', $asOfDate)
            ->pluck('amount_project_currency');

        $total = '0.00';
        foreach ($amounts as $amount) {
            $total = bcadd($total, $this->money($amount), 2);
        }

        return bcadd($total, '0', 2);
    }

    /**
     * Nama klien proyek apa adanya; null bila proyek tanpa
     * klien atau baris klien tidak ada/terarsip. Dimuat tanpa
     * global scope HANYA sesudah gerbang SCurveService lolos
     * (pola findProject SCurveService), agar nama tampil
     * deterministik untuk aktor yang sudah terautorisasi baca.
     */
    private function clientName(Project $project): ?string
    {
        if ($project->client_id === null) {
            return null;
        }

        $client = Client::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($project->client_id);

        if ($client === null) {
            return null;
        }

        $name = trim((string) $client->name);

        return $name !== '' ? $name : null;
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

    private function money(mixed $value): string
    {
        return bcadd((string) $value, '0', 2);
    }

    private function toDateString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr(trim((string) $value), 0, 10);
    }
}
