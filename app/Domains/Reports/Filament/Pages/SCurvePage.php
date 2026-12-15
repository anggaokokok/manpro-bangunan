<?php

namespace App\Domains\Reports\Filament\Pages;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Reports\Exports\CurveExport;
use App\Domains\Reports\Filament\Widgets\Support\DashboardFormat;
use App\Domains\Reports\Services\ReportExportService;
use App\Domains\Reports\Services\SCurveService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Maatwebsite\Excel\Facades\Excel;
use UnitEnum;

/**
 * Halaman baca kurva-S aktual dan deviasi proyek (Task 1
 * Tahap 8): form pilih proyek (opsi = proyek dalam
 * withinReadScope aktor, termasuk yang Closed) lalu tabel
 * titik (tanggal, rencana kumulatif, aktual kumulatif,
 * selisih pada tanggal yang sama bila ada) dan ringkasan
 * deviasi dari SCurveService::forProject. Tidak ada tulis
 * dari halaman ini mana pun; kegagalan baca (proyek terarsip /
 * aktor di luar scope) menampilkan petunjuk pemilihan lagi,
 * bukan error halaman (pola BudgetActualPage).
 * Aksi ekspor_excel/ekspor_pdf (Task 4 Tahap 8) mengunduh
 * data kurva proyek terpilih dari baris ReportExportService
 * yang sama.
 */
class SCurvePage extends Page
{
    use InteractsWithForms;

    protected string $view = 'filament.reports.s-curve';

    protected static ?string $slug = 'kurva-s';

    protected static string|UnitEnum|null $navigationGroup = 'Laporan & Analisis';

    protected static ?string $navigationLabel = 'Kurva-S';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    protected static ?int $navigationSort = 2;

    /**
     * State form: ['project_id' => int|string|null].
     *
     * @var array<string, mixed>
     */
    public array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('reports.curve.view');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->options(fn (): array => $this->projectOptions())
                    ->searchable()
                    ->live(),
            ])
            ->statePath('data');
    }

    /**
     * Ekspor Excel/PDF data kurva proyek terpilih dari baris
     * ReportExportService yang sama; digerbang
     * reports.exports.create dan visible hanya bila proyek
     * terpilih. EXCHANGE_RATE_NOT_FOUND dari service pemilik
     * menjadi error aksi (notifikasi), bukan angka parsial.
     *
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        $canExport = static function (): bool {
            $user = auth()->user();

            return $user instanceof User && $user->can('reports.exports.create');
        };

        return [
            Action::make('ekspor_excel')
                ->label('Ekspor Excel')
                ->visible(fn (): bool => $this->selectedProjectId() !== null && $canExport())
                ->action(function (): mixed {
                    $actor = auth()->user();
                    $projectId = $this->selectedProjectId();

                    if (! $actor instanceof User || $projectId === null || ! $actor->can('reports.exports.create')) {
                        abort(403);
                    }

                    try {
                        $rows = app(ReportExportService::class)->curveRows($projectId, $actor);

                        return Excel::download(
                            new CurveExport(collect($rows)),
                            'kurva-'.$this->selectedProjectCode().'-'.now()->format('Ymd').'.xlsx',
                        );
                    } catch (AuthorizationException) {
                        abort(403);
                    } catch (ModelNotFoundException) {
                        Notification::make()
                            ->title('Proyek tidak ditemukan atau tidak lagi terbaca.')
                            ->danger()
                            ->send();

                        return null;
                    } catch (DomainException $e) {
                        if ($e->getMessage() !== 'EXCHANGE_RATE_NOT_FOUND') {
                            throw $e;
                        }

                        Notification::make()
                            ->title('Kurs untuk satu komponen mata uang asing tidak ditemukan pada tanggal komponennya (EXCHANGE_RATE_NOT_FOUND).')
                            ->danger()
                            ->send();

                        return null;
                    }
                }),
            Action::make('ekspor_pdf')
                ->label('Ekspor PDF')
                ->visible(fn (): bool => $this->selectedProjectId() !== null && $canExport())
                ->action(function (): mixed {
                    $actor = auth()->user();
                    $projectId = $this->selectedProjectId();

                    if (! $actor instanceof User || $projectId === null || ! $actor->can('reports.exports.create')) {
                        abort(403);
                    }

                    try {
                        $service = app(ReportExportService::class);
                        $rows = $service->curveRows($projectId, $actor);
                        $pdf = $service->pdfForRows('Kurva-S', $rows);

                        return response()->streamDownload(
                            static function () use ($pdf): void {
                                echo $pdf;
                            },
                            'kurva-'.$this->selectedProjectCode().'-'.now()->format('Ymd').'.pdf',
                            ['Content-Type' => 'application/pdf'],
                        );
                    } catch (AuthorizationException) {
                        abort(403);
                    } catch (ModelNotFoundException) {
                        Notification::make()
                            ->title('Proyek tidak ditemukan atau tidak lagi terbaca.')
                            ->danger()
                            ->send();

                        return null;
                    } catch (DomainException $e) {
                        if ($e->getMessage() !== 'EXCHANGE_RATE_NOT_FOUND') {
                            throw $e;
                        }

                        Notification::make()
                            ->title('Kurs untuk satu komponen mata uang asing tidak ditemukan pada tanggal komponennya (EXCHANGE_RATE_NOT_FOUND).')
                            ->danger()
                            ->send();

                        return null;
                    }
                }),
        ];
    }

    /**
     * Opsi proyek dalam scope baca lenient aktor (pola
     * BudgetActualPage::projectOptions): aktor platform tanpa
     * filter; aktor terikat hanya company-nya, dan bila
     * terikat cabang hanya baris branch-nya sendiri atau
     * baris level company (branch null). Proyek Closed tetap
     * masuk opsi.
     *
     * @return array<int, string>
     */
    private function projectOptions(): array
    {
        $query = Project::query()->orderBy('code');
        $actor = auth()->user();

        if ($actor instanceof User && $actor->company_id !== null) {
            $query->where('company_id', (int) $actor->company_id);

            if ($actor->branch_id !== null) {
                $branchId = (int) $actor->branch_id;

                $query->where(static function (Builder $query) use ($branchId): void {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branchId);
                });
            }
        }

        $options = [];
        foreach ($query->get() as $project) {
            $options[(int) $project->id] = trim(((string) $project->code).' - '.((string) $project->name));
        }

        return $options;
    }

    /**
     * Hasil service untuk proyek terpilih, atau null bila
     * belum ada pilihan / proyek tidak terbaca lagi oleh
     * aktor (terarsip atau di luar scope). Rate snapshot
     * komponen yang hilang tampil sebagai pesan error
     * (fail-closed service tetap melempar; halaman tidak
     * menampilkan angka parsial).
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $result = null;
        $error = null;
        $rows = [];
        $projectId = $this->data['project_id'] ?? null;
        $actor = auth()->user();

        if ($projectId !== null && $projectId !== '' && $actor instanceof User) {
            try {
                $result = app(SCurveService::class)->forProject((int) $projectId, $actor);
                $rows = $this->curveRows($result);
            } catch (AuthorizationException|ModelNotFoundException) {
                $result = null;
            } catch (DomainException) {
                $error = 'Kurs untuk satu komponen mata uang asing tidak ditemukan pada tanggal komponennya (EXCHANGE_RATE_NOT_FOUND).';
            }
        }

        return [
            'sCurve' => $result,
            'sCurveError' => $error,
            'curveRows' => $rows,
            'projectLabel' => $result !== null ? ($this->projectOptions()[(int) $projectId] ?? null) : null,
        ];
    }

    /**
     * Gabungan titik rencana dan aktual per tanggal terurut;
     * selisih hanya bila kedua titik ada pada tanggal yang
     * sama (aktual - rencana, bcmath skala 4).
     *
     * @param  array<string, mixed>  $result
     * @return list<array{curve_date: string, planned_cumulative_percent: string|null, actual_cumulative_percent: string|null, difference_percent: string|null, date_label: string, planned_width: ?string, actual_width: ?string, difference_label: ?string, difference_badge_color: ?string, difference_badge_label: ?string}>
     */
    private function curveRows(array $result): array
    {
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
            $planned = $plannedByDate[$date] ?? null;
            $actual = $actualByDate[$date] ?? null;

            $difference = $planned !== null && $actual !== null
                ? bcsub($actual, $planned, 4)
                : null;
            [$badgeColor, $badgeLabel] = $this->differenceBadge($difference);

            $rows[] = [
                'curve_date' => $date,
                'planned_cumulative_percent' => $planned,
                'actual_cumulative_percent' => $actual,
                'difference_percent' => $difference,
                'date_label' => DashboardFormat::dateId($date) ?? $date,
                'planned_width' => DashboardFormat::clampPercent($planned),
                'actual_width' => DashboardFormat::clampPercent($actual),
                'difference_label' => $difference !== null ? DashboardFormat::signedPercent($difference) : null,
                'difference_badge_color' => $badgeColor,
                'difference_badge_label' => $badgeLabel,
            ];
        }

        return $rows;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function differenceBadge(?string $difference): array
    {
        if ($difference === null) {
            return [null, null];
        }

        return match (bccomp($difference, '0', 4)) {
            -1 => ['danger', 'Tertinggal '.DashboardFormat::percent(DashboardFormat::absolute($difference))],
            1 => ['success', 'Lebih maju '.DashboardFormat::percent($difference)],
            default => ['warning', 'Sesuai rencana'],
        };
    }

    private function selectedProjectId(): ?int
    {
        $projectId = $this->data['project_id'] ?? null;

        return $projectId !== null && $projectId !== '' ? (int) $projectId : null;
    }

    private function selectedProjectCode(): string
    {
        $projectId = $this->selectedProjectId();

        if ($projectId === null) {
            return '';
        }

        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($projectId);

        return $project !== null ? (string) $project->code : '';
    }
}
