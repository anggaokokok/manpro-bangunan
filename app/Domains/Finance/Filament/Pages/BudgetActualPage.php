<?php

namespace App\Domains\Finance\Filament\Pages;

use App\Domains\Contract\Models\Project;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Master\Models\User;
use App\Domains\Reports\Exports\BudgetActualExport;
use App\Domains\Reports\Services\ReportExportService;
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
 * Halaman baca budget vs actual per RabItem dan overhead
 * proyek (Task 8 Tahap 7): form pilih proyek (opsi = proyek
 * dalam withinReadScope aktor, termasuk yang Closed) lalu
 * tabel item (budget, komponen actual, actual, variance),
 * total, dan overhead proyek dari
 * BudgetActualService::forProject. Tidak ada tulis dari
 * halaman ini mana pun; kegagalan baca (proyek terarsip /
 * aktor di luar scope) menampilkan petunjuk pemilihan lagi,
 * bukan error halaman.
 */
class BudgetActualPage extends Page
{
    use InteractsWithForms;

    protected string $view = 'filament.finance.budget-actual';

    protected static ?string $slug = 'budget-actual';

    protected static string|UnitEnum|null $navigationGroup = 'Laporan & Analisis';

    protected static ?string $navigationLabel = 'Budget vs Aktual';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartBar;

    protected static ?int $navigationSort = 1;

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

        return $user instanceof User && $user->can('finance.budget-actual.view');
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
     * Ekspor Excel/PDF register budget-actual proyek terpilih
     * dari baris ReportExportService yang sama; digerbang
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
                        $rows = app(ReportExportService::class)->budgetActualRows($projectId, $actor);

                        return Excel::download(
                            new BudgetActualExport(collect($rows)),
                            'budget-actual-'.$this->selectedProjectCode().'-'.now()->format('Ymd').'.xlsx',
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
                        $rows = $service->budgetActualRows($projectId, $actor);
                        $pdf = $service->pdfForRows('Budget vs Actual', $rows);

                        return response()->streamDownload(
                            static function () use ($pdf): void {
                                echo $pdf;
                            },
                            'budget-actual-'.$this->selectedProjectCode().'-'.now()->format('Ymd').'.pdf',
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
     * FinancialTransactionResource::getEloquentQuery):
     * aktor platform tanpa filter; aktor terikat hanya
     * company-nya, dan bila terikat cabang hanya baris
     * branch-nya sendiri atau baris level company
     * (branch null). Proyek Closed tetap masuk opsi.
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
     * Aksi ekspor_excel/ekspor_pdf (Task 4 Tahap 8) mengunduh
     * register budget-actual proyek terpilih dari baris
     * ReportExportService yang sama.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $result = null;
        $error = null;
        $projectId = $this->data['project_id'] ?? null;
        $actor = auth()->user();

        if ($projectId !== null && $projectId !== '' && $actor instanceof User) {
            try {
                $result = app(BudgetActualService::class)->forProject((int) $projectId, $actor);
            } catch (AuthorizationException|ModelNotFoundException) {
                $result = null;
            } catch (DomainException) {
                $error = 'Kurs untuk satu komponen mata uang asing tidak ditemukan pada tanggal komponennya (EXCHANGE_RATE_NOT_FOUND).';
            }
        }

        return [
            'budgetActual' => $result,
            'budgetActualError' => $error,
            'projectLabel' => $result !== null ? ($this->projectOptions()[(int) $projectId] ?? null) : null,
        ];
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
