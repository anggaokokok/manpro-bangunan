<?php

namespace App\Domains\Reports\Filament\Pages;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Reports\Services\SCurveService;
use DomainException;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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
 */
class SCurvePage extends Page
{
    use InteractsWithForms;

    protected string $view = 'filament.reports.s-curve';

    protected static ?string $slug = 'kurva-s';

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

        return ['sCurve' => $result, 'sCurveError' => $error, 'curveRows' => $rows];
    }

    /**
     * Gabungan titik rencana dan aktual per tanggal terurut;
     * selisih hanya bila kedua titik ada pada tanggal yang
     * sama (aktual - rencana, bcmath skala 4).
     *
     * @param  array<string, mixed>  $result
     * @return list<array{curve_date: string, planned_cumulative_percent: string|null, actual_cumulative_percent: string|null, difference_percent: string|null}>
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

            $rows[] = [
                'curve_date' => $date,
                'planned_cumulative_percent' => $planned,
                'actual_cumulative_percent' => $actual,
                'difference_percent' => $planned !== null && $actual !== null
                    ? bcsub($actual, $planned, 4)
                    : null,
            ];
        }

        return $rows;
    }
}
