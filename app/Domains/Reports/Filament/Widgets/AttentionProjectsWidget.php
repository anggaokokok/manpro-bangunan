<?php

namespace App\Domains\Reports\Filament\Widgets;

use App\Domains\Master\Models\User;
use App\Domains\Reports\Filament\Widgets\Support\DashboardFormat;
use App\Domains\Reports\Services\DashboardService;
use DomainException;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

/**
 * Widget tabel proyek perlu perhatian dashboard direksi
 * (Task 2 Tahap 8): baris DashboardService::attentionProjects
 * user terautentikasi (deviasi jadwal paling tertinggal dulu;
 * tanpa baseline revisi berjalan tampil "—"). Read-only murni:
 * tidak menulis apa pun dan tidak menerima angka dari form.
 * EXCHANGE_RATE_NOT_FOUND dari service komponen dipropagasikan
 * DashboardService fail-closed (ruling P5) dan ditampilkan di
 * sini sebagai error permukaan baca — bukan angka parsial.
 */
class AttentionProjectsWidget extends Widget
{
    protected string $view = 'filament.reports.widgets.attention-projects';

    protected static ?int $sort = 1;

    /**
     * @var int|string|array<string, int|string|null>
     */
    protected int|string|array $columnSpan = 2;

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('reports.dashboard.view');
    }

    /**
     * @return array{attentionProjects: list<array<string, mixed>>, attentionError: ?string}
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $rows = [];
        $error = null;

        if ($user instanceof User) {
            try {
                $rows = array_map($this->enrichRow(...), app(DashboardService::class)->attentionProjects($user));
            } catch (DomainException $e) {
                $error = 'Tabel proyek perlu perhatian tidak dapat dimuat ('.$e->getMessage().').';
            }
        }

        return ['attentionProjects' => $rows, 'attentionError' => $error];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function enrichRow(array $row): array
    {
        $actual = (string) $row['actual_cumulative_percent'];
        $variance = $row['schedule_variance_percent'] !== null ? (string) $row['schedule_variance_percent'] : null;
        $planned = DashboardFormat::plannedPercent($actual, $variance);
        $costVariance = (string) $row['cost_variance_amount'];
        $currency = (string) $row['currency_code'];
        $endDate = $row['end_date'] ?? null;

        $row['planned_percent'] = $planned;
        $row['actual_width'] = self::clampPercent($actual);
        $row['planned_width'] = $planned !== null ? self::clampPercent($planned) : null;
        $row['schedule_badge'] = $this->scheduleBadge($variance);
        $row['cost_badge'] = $this->costBadge($costVariance, $currency);
        $row['last_invoice_date_label'] = $this->lastInvoiceDateLabel($row['last_invoice_number'] ?? null, $row['last_invoice_date'] ?? null);
        $row['end_date_label'] = $endDate !== null ? Carbon::parse((string) $endDate)->format('d/m/Y') : null;
        $row['days_remaining'] = $endDate !== null
            ? (int) Carbon::now()->startOfDay()->diffInDays(Carbon::parse((string) $endDate)->startOfDay(), false)
            : null;

        return $row;
    }

    private static function clampPercent(string $percent): string
    {
        if (bccomp($percent, '100', 4) > 0) {
            return '100';
        }

        return bccomp($percent, '0', 4) < 0 ? '0' : bcadd($percent, '0', 4);
    }

    /**
     * @return array{color: string, label: string}
     */
    private function scheduleBadge(?string $variance): array
    {
        if ($variance === null) {
            return ['color' => 'gray', 'label' => 'Belum ada baseline RAB Approved'];
        }

        return match (bccomp($variance, '0', 4)) {
            -1 => ['color' => 'danger', 'label' => 'Tertinggal '.DashboardFormat::percent(self::absolute($variance))],
            1 => ['color' => 'success', 'label' => 'Lebih maju '.DashboardFormat::percent($variance)],
            default => ['color' => 'warning', 'label' => 'Sesuai rencana 0%'],
        };
    }

    /**
     * @return array{color: string, label: string}
     */
    private function costBadge(string $costVariance, string $currency): array
    {
        return match (bccomp($costVariance, '0', 2)) {
            1 => ['color' => 'success', 'label' => 'Hemat '.DashboardFormat::money($costVariance, $currency)],
            -1 => ['color' => 'danger', 'label' => 'Over-budget '.DashboardFormat::money(self::absolute($costVariance), $currency)],
            default => ['color' => 'warning', 'label' => 'Sesuai anggaran'],
        };
    }

    private function lastInvoiceDateLabel(mixed $number, mixed $date): ?string
    {
        if (! filled($number)) {
            return null;
        }

        return filled($date) ? Carbon::parse((string) $date)->format('d/m/Y') : '—';
    }

    private static function absolute(string $amount): string
    {
        return str_starts_with($amount, '-') ? substr($amount, 1) : $amount;
    }
}
