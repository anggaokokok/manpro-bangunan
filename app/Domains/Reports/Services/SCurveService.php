<?php

namespace App\Domains\Reports\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Kurva-S aktual dan deviasi satu proyek (Task 1 Tahap 8).
 * READ-ONLY MURNI: service ini tidak pernah menulis model apa
 * pun; seluruh angka diturunkan dari data pemiliknya pada saat
 * dibaca.
 *
 * Kurva rencana = snapshot ScheduleCurveService::
 * curveForRevision apa adanya (tidak pernah dihitung ulang /
 * ditulis di sini). Kurva aktual dibangun dari entry Approved
 * item-item revisi Approved berjalan proyek (pola
 * BudgetActualService::forProject) per tanggal period_end
 * opname yang meng-Approved-kannya: kumulatif per item pada
 * tanggal D adalah jumlah period_volume Approved item itu
 * ber-period_end <= D; persen fisik per item pola
 * ProgressEntryService::physicalPercent; kontribusi terbobot
 * = bcdiv(bcmul(physical, weight_percent, 6), '100', 6);
 * aktual proyek pada D adalah jumlah kontribusi seluruh item,
 * diskalakan bcadd(..., '0', 4). Entry Approved tanpa
 * opname_period_id (tidak ada pada jalur existing) ikut
 * terhitung pada progress_date-nya sebagai backstop
 * terdokumentasi lewat COALESCE pada join kiri yang sama —
 * definisi Global Constraints Tahap 8, bukan snapshot
 * cumulative_volume entry.
 *
 * Deviasi jadwal pada tanggal acuan = aktual kumulatif -
 * rencana kumulatif (bcsub skala 4; positif di depan rencana).
 * Deviasi biaya = totals.variance_amount BudgetActualService
 * apa adanya (tanpa hitung ulang ledger di domain ini).
 * Seluruh entry Approved revisi berjalan dimuat dalam SATU
 * query lalu dikelompokkan per item/per tanggal di memori
 * (dilarang query per item pada jalur kurva baru).
 */
class SCurveService
{
    use ChecksCompanyBranch;

    public function __construct(
        private readonly BudgetActualService $budgetActualService,
        private readonly ScheduleCurveService $scheduleCurveService,
    ) {}

    /**
     * Kurva-S rencana vs aktual beserta deviasi satu proyek
     * pada tanggal acuan.
     *
     * @return array{project_id: int, currency_code: string, rab_revision_id: int|null, as_of: string, planned: list<array{curve_date: string, daily_weight_percent: string, cumulative_weight_percent: string}>, actual: list<array{curve_date: string, cumulative_weight_percent: string}>, deviation: array{as_of: string, planned_cumulative_percent: string, actual_cumulative_percent: string, schedule_variance_percent: string, cost_variance_amount: string}}
     *
     * @throws AuthorizationException Bila aktor di luar withinReadScope proyek
     * @throws DomainException EXCHANGE_RATE_NOT_FOUND Bila rate snapshot komponen budget-actual tidak ada (dari service pemilik, fail-closed)
     * @throws ModelNotFoundException Bila proyek tidak ditemukan/terarsip
     */
    public function forProject(int $projectId, User $actor, ?DateTimeImmutable $asOf = null): array
    {
        $asOfDate = $asOf !== null ? $asOf->format('Y-m-d') : now()->toDateString();

        $project = $this->findProject($projectId);
        $this->assertWithinReadScope($actor, $project);

        $budgetActual = $this->budgetActualService->forProject($projectId, $actor);
        $rabRevisionId = $budgetActual['rab_revision_id'] !== null ? (int) $budgetActual['rab_revision_id'] : null;
        $costVariance = bcadd((string) $budgetActual['totals']['variance_amount'], '0', 2);

        if ($rabRevisionId === null) {
            return $this->result($project, $budgetActual, $asOfDate, [], [], '0.0000', '0.0000', $costVariance);
        }

        $planned = $this->plannedPoints($rabRevisionId);
        $actual = $this->actualPoints($rabRevisionId, $asOfDate);
        $plannedCumulative = $this->plannedCumulativeAt($planned, $asOfDate);
        $actualCumulative = $actual !== [] ? $actual[count($actual) - 1]['cumulative_weight_percent'] : '0.0000';

        return $this->result(
            $project,
            $budgetActual,
            $asOfDate,
            $planned,
            $actual,
            $plannedCumulative,
            $actualCumulative,
            $costVariance,
        );
    }

    /**
     * Susun bentuk hasil terkunci brief; deviasi jadwal selalu
     * string skala 4 (termasuk tanpa revisi Approved).
     *
     * @param  array<string, mixed>  $budgetActual
     * @param  list<array{curve_date: string, daily_weight_percent: string, cumulative_weight_percent: string}>  $planned
     * @param  list<array{curve_date: string, cumulative_weight_percent: string}>  $actual
     * @return array{project_id: int, currency_code: string, rab_revision_id: int|null, as_of: string, planned: list<array{curve_date: string, daily_weight_percent: string, cumulative_weight_percent: string}>, actual: list<array{curve_date: string, cumulative_weight_percent: string}>, deviation: array{as_of: string, planned_cumulative_percent: string, actual_cumulative_percent: string, schedule_variance_percent: string, cost_variance_amount: string}}
     */
    private function result(
        Project $project,
        array $budgetActual,
        string $asOfDate,
        array $planned,
        array $actual,
        string $plannedCumulative,
        string $actualCumulative,
        string $costVariance,
    ): array {
        return [
            'project_id' => (int) $project->id,
            'currency_code' => (string) $budgetActual['currency_code'],
            'rab_revision_id' => $budgetActual['rab_revision_id'] !== null ? (int) $budgetActual['rab_revision_id'] : null,
            'as_of' => $asOfDate,
            'planned' => $planned,
            'actual' => $actual,
            'deviation' => [
                'as_of' => $asOfDate,
                'planned_cumulative_percent' => bcadd($plannedCumulative, '0', 4),
                'actual_cumulative_percent' => bcadd($actualCumulative, '0', 4),
                'schedule_variance_percent' => bcsub($actualCumulative, $plannedCumulative, 4),
                'cost_variance_amount' => bcadd($costVariance, '0', 2),
            ],
        ];
    }

    /**
     * Titik rencana snapshot apa adanya (urut curve_date
     * existing dari ScheduleCurveService), ternormalisasi
     * string skala 6 untuk persennya.
     *
     * @return list<array{curve_date: string, daily_weight_percent: string, cumulative_weight_percent: string}>
     */
    private function plannedPoints(int $rabRevisionId): array
    {
        $points = [];

        foreach ($this->scheduleCurveService->curveForRevision($rabRevisionId) as $point) {
            $points[] = [
                'curve_date' => $this->toDateString($point->curve_date),
                'daily_weight_percent' => bcadd((string) $point->daily_weight_percent, '0', 6),
                'cumulative_weight_percent' => bcadd((string) $point->cumulative_weight_percent, '0', 6),
            ];
        }

        return $points;
    }

    /**
     * Kumulatif rencana pada tanggal acuan: titik terakhir
     * ber-curve_date <= acuan (sebelum titik pertama '0.0000';
     * sesudah titik terakhir nilai titik terakhir), diskalakan
     * bcadd(..., '0', 4).
     *
     * @param  list<array{curve_date: string, daily_weight_percent: string, cumulative_weight_percent: string}>  $planned
     */
    private function plannedCumulativeAt(array $planned, string $asOfDate): string
    {
        $cumulative = '0.0000';

        foreach ($planned as $point) {
            if (strcmp($point['curve_date'], $asOfDate) > 0) {
                break;
            }

            $cumulative = bcadd($point['cumulative_weight_percent'], '0', 4);
        }

        return bcadd($cumulative, '0', 4);
    }

    /**
     * Satu titik per tanggal period_end berbeda (<= acuan)
     * dari entry Approved item revisi berjalan, terurut naik;
     * nilai titik = aktual proyek kumulatif pada tanggal itu.
     *
     * @return list<array{curve_date: string, cumulative_weight_percent: string}>
     */
    private function actualPoints(int $rabRevisionId, string $asOfDate): array
    {
        $items = $this->revisionItems($rabRevisionId);

        if ($items === []) {
            return [];
        }

        $volumesByItemDate = $this->approvedVolumesByItemDate(array_keys($items));
        $dates = $this->pointDates($volumesByItemDate, $asOfDate);

        if ($dates === []) {
            return [];
        }

        $cumulativeByItem = array_fill_keys(array_keys($items), '0.0000');
        $points = [];

        foreach ($dates as $date) {
            foreach ($items as $itemId => $item) {
                $volumeOnDate = $volumesByItemDate[$itemId][$date] ?? null;

                if ($volumeOnDate !== null) {
                    $cumulativeByItem[$itemId] = bcadd($cumulativeByItem[$itemId], $volumeOnDate, 4);
                }
            }

            $points[] = [
                'curve_date' => $date,
                'cumulative_weight_percent' => $this->actualAt($items, $cumulativeByItem),
            ];
        }

        return $points;
    }

    /**
     * Aktual proyek dari kumulatif per item: per item persen
     * fisik pola physicalPercent (volume <= 0 -> '0.0000'),
     * kontribusi terbobot bcdiv(bcmul(physical, weight, 6),
     * '100', 6), total diskalakan bcadd(..., '0', 4).
     *
     * @param  array<int, array{volume: string, weight_percent: string}>  $items
     * @param  array<int, string>  $cumulativeByItem
     */
    private function actualAt(array $items, array $cumulativeByItem): string
    {
        $total = '0.0000';

        foreach ($items as $itemId => $item) {
            $physical = bccomp($item['volume'], '0', 4) <= 0
                ? '0.0000'
                : bcmul(bcdiv($cumulativeByItem[$itemId], $item['volume'], 6), '100', 4);
            $contribution = bcdiv(bcmul($physical, $item['weight_percent'], 6), '100', 6);

            $total = bcadd($total, $contribution, 6);
        }

        return bcadd($total, '0', 4);
    }

    /**
     * Item revisi berjalan (tanpa terarsip) terurut id, sebagai
     * peta id => volume/bobot ternormalisasi skala 4. Satu
     * query untuk seluruh item.
     *
     * @return array<int, array{volume: string, weight_percent: string}>
     */
    private function revisionItems(int $rabRevisionId): array
    {
        $items = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_revision_id', $rabRevisionId)
            ->orderBy('id')
            ->get(['id', 'volume', 'weight_percent']);

        $byId = [];

        foreach ($items as $item) {
            $byId[(int) $item->id] = [
                'volume' => bcadd((string) $item->volume, '0', 4),
                'weight_percent' => bcadd((string) $item->weight_percent, '0', 4),
            ];
        }

        return $byId;
    }

    /**
     * Volume Approved per item per tanggal titik dalam SATU
     * query: join kiri opname_periods untuk period_end dengan
     * COALESCE ke progress_date sebagai backstop entry tanpa
     * kelompok (pola tanpa global scope + whereNull deleted_at
     * existing). Pengelompokan per item/per tanggal di memori.
     *
     * @param  list<int>  $itemIds
     * @return array<int, array<string, string>>
     */
    private function approvedVolumesByItemDate(array $itemIds): array
    {
        $rows = ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('progress_entries.deleted_at')
            ->leftJoin('opname_periods', 'opname_periods.id', '=', 'progress_entries.opname_period_id')
            ->where('progress_entries.status', ProgressEntry::STATUS_APPROVED)
            ->whereIn('progress_entries.rab_item_id', $itemIds)
            ->select([
                'progress_entries.rab_item_id',
                'progress_entries.period_volume',
                DB::raw('COALESCE(opname_periods.period_end, progress_entries.progress_date) AS curve_date'),
            ])
            ->orderBy('progress_entries.rab_item_id')
            ->orderBy('curve_date')
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            $itemId = (int) $row->rab_item_id;
            $date = $this->toDateString($row->curve_date);
            $grouped[$itemId][$date] = bcadd($grouped[$itemId][$date] ?? '0.0000', (string) $row->period_volume, 4);
        }

        return $grouped;
    }

    /**
     * Tanggal titik berbeda terurut naik dan <= acuan.
     *
     * @param  array<int, array<string, string>>  $volumesByItemDate
     * @return list<string>
     */
    private function pointDates(array $volumesByItemDate, string $asOfDate): array
    {
        $dates = [];

        foreach ($volumesByItemDate as $byDate) {
            foreach (array_keys($byDate) as $date) {
                if (strcmp($date, $asOfDate) <= 0) {
                    $dates[$date] = true;
                }
            }
        }

        $sorted = array_keys($dates);
        sort($sorted, SORT_STRING);

        return $sorted;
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
     * @throws AuthorizationException Bila aktor di luar withinReadScope proyek
     */
    private function assertWithinReadScope(User $actor, Project $project): void
    {
        if (! $this->withinReadScope($actor, $project)) {
            throw new AuthorizationException('Aktor berada di luar scope baca proyek.');
        }
    }

    private function toDateString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr(trim((string) $value), 0, 10);
    }
}
