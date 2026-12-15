<?php

namespace App\Domains\Reports\Filament\Widgets;

use App\Domains\Contract\Filament\Resources\ProjectResource;
use App\Domains\Field\Filament\Resources\DailyReportResource;
use App\Domains\Finance\Filament\Resources\InvoiceResource;
use App\Domains\Master\Models\User;
use App\Domains\Reports\Services\DashboardService;
use DomainException;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

/**
 * Widget kartu ringkasan dashboard direksi (Task 2 Tahap 8):
 * keenam kartu dari DashboardService::summary user terautentikasi
 * (proyek aktif, nilai kontrak, kas masuk bulan acuan, piutang,
 * hutang — per mata uang sebagai baris terpisah, tidak pernah
 * dijumlah lintas mata uang — dan approval pending). Read-only
 * murni: tidak menulis apa pun dan tidak menerima angka dari
 * form. Kegagalan baca ditampilkan sebagai pesan error, bukan
 * angka karangan.
 */
class DashboardStatsWidget extends Widget
{
    protected string $view = 'filament.reports.widgets.dashboard-stats';

    protected static ?int $sort = 0;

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
     * @return array{summary: array<string, mixed>|null, summaryError: ?string, userName: string, companyLabel: string, asOfLabel: ?string, cashMonthLabel: ?string, quickActions: list<array{label: string, url: string}>}
     */
    protected function getViewData(): array
    {
        $user = auth()->user();
        $summary = null;
        $error = null;

        if ($user instanceof User) {
            try {
                $summary = app(DashboardService::class)->summary($user);
            } catch (DomainException $e) {
                $error = 'Kartu ringkasan tidak dapat dimuat ('.$e->getMessage().').';
            }
        }

        return [
            'summary' => $summary,
            'summaryError' => $error,
            'userName' => $user instanceof User ? (string) $user->name : '',
            'companyLabel' => $user instanceof User ? $this->companyLabel($user) : '',
            'asOfLabel' => $summary !== null ? $this->asOfLabel((string) $summary['as_of']) : null,
            'cashMonthLabel' => $summary !== null ? $this->cashMonthLabel((string) $summary['as_of']) : null,
            'quickActions' => $user instanceof User ? $this->quickActions($user) : [],
        ];
    }

    private function companyLabel(User $user): string
    {
        if ($user->company_id === null) {
            return 'Platform (semua company)';
        }

        $name = $user->company()->value('name');

        return filled($name) ? (string) $name : '—';
    }

    private function asOfLabel(string $asOf): ?string
    {
        $date = Carbon::createFromFormat('Y-m-d', $asOf);

        return $date === false ? null : $date->locale('id')->translatedFormat('l, d F Y');
    }

    private function cashMonthLabel(string $asOf): ?string
    {
        $date = Carbon::createFromFormat('Y-m-d', $asOf);

        return $date === false ? null : $date->locale('id')->translatedFormat('F Y');
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private function quickActions(User $user): array
    {
        $specs = [
            ['Tambah Proyek', 'contract.projects.create', ProjectResource::class],
            ['Laporan Harian', 'field.daily-reports.create', DailyReportResource::class],
            ['Invoice', 'finance.invoices.create', InvoiceResource::class],
        ];
        $actions = [];
        foreach ($specs as [$label, $permission, $resource]) {
            if ($user->can($permission)) {
                $actions[] = ['label' => $label, 'url' => $resource::getUrl('create', panel: 'admin')];
            }
        }

        return $actions;
    }
}
