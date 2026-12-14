<?php

namespace App\Domains\Reports\Filament\Widgets;

use App\Domains\Master\Models\User;
use App\Domains\Reports\Services\DashboardService;
use DomainException;
use Filament\Widgets\Widget;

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
     * @return array{summary: array<string, mixed>|null, summaryError: ?string}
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

        return ['summary' => $summary, 'summaryError' => $error];
    }
}
