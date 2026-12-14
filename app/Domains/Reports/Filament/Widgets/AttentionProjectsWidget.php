<?php

namespace App\Domains\Reports\Filament\Widgets;

use App\Domains\Master\Models\User;
use App\Domains\Reports\Services\DashboardService;
use DomainException;
use Filament\Widgets\Widget;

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
                $rows = app(DashboardService::class)->attentionProjects($user);
            } catch (DomainException $e) {
                $error = 'Tabel proyek perlu perhatian tidak dapat dimuat ('.$e->getMessage().').';
            }
        }

        return ['attentionProjects' => $rows, 'attentionError' => $error];
    }
}
