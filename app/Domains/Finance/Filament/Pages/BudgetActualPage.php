<?php

namespace App\Domains\Finance\Filament\Pages;

use App\Domains\Contract\Models\Project;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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

        return ['budgetActual' => $result, 'budgetActualError' => $error];
    }
}
