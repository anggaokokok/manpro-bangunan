<?php

namespace App\Domains\Reports\Filament\Pages;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Reports\Services\OwnerReportService;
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
use UnitEnum;

/**
 * Halaman laporan owner (Task 3 Tahap 8): form pilih proyek
 * (opsi = proyek dalam scope baca lenient aktor, termasuk
 * yang Closed) lalu badan halaman menampilkan array
 * OwnerReportService::forProject yang sama dengan sumber PDF
 * (satu sumber angka — halaman dan PDF tidak pernah berbeda
 * rumus). Aksi unduh_pdf mengembalikan streamDownload atas
 * pdfForProject bernama laporan-owner-{code}-{as_of}.pdf.
 * Tidak ada tulis dari halaman ini mana pun; kegagalan baca
 * (proyek terarsip / aktor di luar scope) menampilkan
 * petunjuk pemilihan lagi, bukan error halaman (pola
 * SCurvePage/BudgetActualPage), dan rate snapshot komponen
 * yang hilang tampil sebagai pesan error fail-closed.
 */
class OwnerReportPage extends Page
{
    use InteractsWithForms;

    protected string $view = 'filament.reports.owner-report';

    protected static ?string $slug = 'laporan-owner';

    protected static string|UnitEnum|null $navigationGroup = 'Laporan & Analisis';

    protected static ?string $navigationLabel = 'Laporan Owner';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static ?int $navigationSort = 3;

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

        return $user instanceof User && $user->can('reports.owner-report.view');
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
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('unduh_pdf')
                ->label('Unduh PDF')
                ->color('primary')
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->visible(fn (): bool => $this->selectedProjectId() !== null)
                ->action(function (): mixed {
                    $actor = auth()->user();
                    $projectId = $this->selectedProjectId();

                    if (! $actor instanceof User || $projectId === null) {
                        return null;
                    }

                    try {
                        $service = app(OwnerReportService::class);
                        $report = $service->forProject($projectId, $actor);
                        $pdf = $service->pdfForProject($projectId, $actor);

                        return response()->streamDownload(
                            static function () use ($pdf): void {
                                echo $pdf;
                            },
                            'laporan-owner-'.$report['project_code'].'-'.$report['as_of'].'.pdf',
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
                    } catch (DomainException) {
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
     * SCurvePage::projectOptions): aktor platform tanpa
     * filter; aktor terikat hanya company-nya, dan bila
     * terikat cabang hanya baris branch-nya sendiri atau
     * baris level company (branch null). Proyek Closed tetap
     * masuk opsi sebagai laporan historis.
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
        $projectId = $this->selectedProjectId();
        $actor = auth()->user();

        if ($projectId !== null && $actor instanceof User) {
            try {
                $result = app(OwnerReportService::class)->forProject($projectId, $actor);
            } catch (AuthorizationException|ModelNotFoundException) {
                $result = null;
            } catch (DomainException) {
                $error = 'Kurs untuk satu komponen mata uang asing tidak ditemukan pada tanggal komponennya (EXCHANGE_RATE_NOT_FOUND).';
            }
        }

        return ['report' => $result, 'reportError' => $error];
    }

    private function selectedProjectId(): ?int
    {
        $projectId = $this->data['project_id'] ?? null;

        return $projectId !== null && $projectId !== '' ? (int) $projectId : null;
    }
}
