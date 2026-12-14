<?php

namespace App\Domains\FieldHR\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\FieldHR\Filament\Resources\Pages\CreatePayrollEntry;
use App\Domains\FieldHR\Filament\Resources\Pages\ListPayrollEntries;
use App\Domains\FieldHR\Filament\Resources\Pages\ViewPayrollEntry;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use DateTimeInterface;
use DomainException;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Resource payroll: form create (proyek mengecualikan Closed,
 * periode awal/akhir, tepat satu sumber worker/subkon aktif
 * terfilter closure query, RabItem proyek opsional, amount
 * teks desimal manual) memanggil PayrollEntryService. TIDAK
 * ADA halaman edit: payroll adalah rekap kewajiban terposting
 * — koreksi lewat entri baru.
 *
 * Daftar mengikuti semantik baca lenient entitas baru:
 * aktor platform tanpa filter; aktor terikat hanya
 * company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch
 * null). Record proyek Closed tetap terbaca sebagai
 * histori; service tetap memeriksa ulang scope strict +
 * Closed + kedua periode sebelum tulis dan alokasi nomor.
 */
class PayrollEntryResource extends Resource
{
    protected static ?string $model = PayrollEntry::class;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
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

        return $query;
    }

    /**
     * Petakan kode exception domain PayrollEntryService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola
     * ToolboxMeetingResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'period_start',
            'PAYROLL_WORKER_NOT_USABLE' => 'worker_id',
            'PAYROLL_SUBCONTRACTOR_NOT_USABLE' => 'subcontractor_id',
            'PAYROLL_RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            default => 'project_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Payroll tidak dapat dibuat untuk proyek Closed.',
            'PERIOD_CLOSED' => 'Periode upah sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode upah belum terdefinisi; transaksi ditolak.',
            'PAYROLL_WORKER_NOT_USABLE' => 'Worker tidak aktif atau berada di luar scope proyek.',
            'PAYROLL_SUBCONTRACTOR_NOT_USABLE' => 'Subkontraktor tidak aktif atau berada di luar scope proyek.',
            'PAYROLL_RAB_ITEM_NOT_USABLE' => 'RabItem tidak milik proyek terpilih.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data payroll tidak valid.'],
        ]);
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat
     * menyajikan string Y-m-d maupun instance DateTime)
     * menjadi string Y-m-d untuk service; kosong menjadi null.
     */
    public static function normalizeFormDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === null || $value === '') {
            return null;
        }

        return trim((string) $value);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', static function (Builder $query): Builder {
                        // Opsi hanya proyek tidak Closed dalam scope
                        // lenient aktor (platform tanpa filter).
                        // Service tetap memeriksa ulang scope strict
                        // + Closed + kedua periode sebelum tulis.
                        $query->where('status', '!=', Project::STATUS_CLOSED);

                        $actor = auth()->user();

                        if ($actor instanceof User && $actor->company_id !== null) {
                            $query->where('company_id', (int) $actor->company_id);

                            if ($actor->branch_id !== null) {
                                $actorBranchId = (int) $actor->branch_id;

                                $query->where(static function (Builder $query) use ($actorBranchId): void {
                                    $query->whereNull('branch_id')
                                        ->orWhere('branch_id', $actorBranchId);
                                });
                            }
                        }

                        return $query;
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang/mata uang payroll mengikuti proyek.'),
                DatePicker::make('period_start')
                    ->label('Awal periode upah')
                    ->required()
                    ->helperText('Format Y-m-d; periode tanggal ini diperiksa.'),
                DatePicker::make('period_end')
                    ->label('Akhir periode upah')
                    ->required()
                    ->helperText('Format Y-m-d; tidak boleh mendahului awal periode; periodenya juga diperiksa.'),
                Select::make('worker_id')
                    ->label('Worker')
                    ->options(static fn (Get $get): array => self::workerOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Isi worker ATAU subkontraktor — tepat satu. Hanya worker aktif se-scope proyek.'),
                Select::make('subcontractor_id')
                    ->label('Subkontraktor')
                    ->options(static fn (Get $get): array => self::subcontractorOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Isi subkontraktor ATAU worker — tepat satu. Hanya subkon aktif se-scope proyek.'),
                Select::make('rab_item_id')
                    ->label('RabItem (opsional)')
                    ->options(static fn (Get $get): array => self::rabItemOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya RabItem proyek terpilih. Murni tautan penelusuran — kosong tetap sah.'),
                TextInput::make('amount')
                    ->label('Amount upah (manual)')
                    ->required()
                    ->helperText('Teks desimal dalam mata uang proyek, maksimal 2 digit desimal, lebih dari nol. Nilai manual apa adanya — bukan hitungan tarif/hari.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('number')
                    ->label('Nomor payroll')
                    ->placeholder('-'),
                TextEntry::make('worker.name')
                    ->label('Worker')
                    ->placeholder('-'),
                TextEntry::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->placeholder('-'),
                TextEntry::make('rabItem.code')
                    ->label('RabItem')
                    ->placeholder('-'),
                TextEntry::make('period_start')
                    ->label('Awal periode')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('period_end')
                    ->label('Akhir periode')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('amount')
                    ->label('Amount upah')
                    ->placeholder('-'),
                TextEntry::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextEntry::make('recorder.name')
                    ->label('Dicatat oleh')
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('created_at')
                    ->label('Dibuat pada')
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('Company')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company')
                    ->searchable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('number')
                    ->label('Nomor payroll')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('worker.name')
                    ->label('Worker')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('period_start')
                    ->label('Awal periode')
                    ->date()
                    ->sortable(),
                TextColumn::make('period_end')
                    ->label('Akhir periode')
                    ->date()
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('Amount')
                    ->sortable(),
                TextColumn::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextColumn::make('recorder.name')
                    ->label('Dicatat oleh')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                ViewAction::make(),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPayrollEntries::route('/'),
            'create' => CreatePayrollEntry::route('/create'),
            'view' => ViewPayrollEntry::route('/{record}'),
        ];
    }

    /**
     * Opsi worker aktif se-scope proyek terpilih (tanpa
     * proyek terpilih: company/branch aktor; platform tanpa
     * filter). Service tetap memeriksa ulang usability
     * master se-scope proyek sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function workerOptionsForProject(mixed $projectId): array
    {
        $query = Worker::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id');

        self::applyMasterScope($query, $projectId);

        return $query->get()
            ->mapWithKeys(static fn (Worker $worker): array => [
                (int) $worker->id => trim((string) $worker->name) !== '' ? trim((string) $worker->name) : (string) $worker->code,
            ])
            ->all();
    }

    /**
     * Opsi subkon aktif se-scope proyek terpilih.
     *
     * @return array<int, string>
     */
    private static function subcontractorOptionsForProject(mixed $projectId): array
    {
        $query = Subcontractor::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id');

        self::applyMasterScope($query, $projectId);

        return $query->get()
            ->mapWithKeys(static fn (Subcontractor $subcontractor): array => [
                (int) $subcontractor->id => trim((string) $subcontractor->name) !== '' ? trim((string) $subcontractor->name) : (string) $subcontractor->code,
            ])
            ->all();
    }

    /**
     * Filter company/branch master mengikuti proyek terpilih
     * (branch master null atau sama dengan branch proyek —
     * pemeriksaan usability service). Tanpa proyek: company/
     * branch aktor; aktor platform tanpa filter.
     *
     * @param  Builder<Worker>|Builder<Subcontractor>  $query
     */
    private static function applyMasterScope(Builder $query, mixed $projectId): void
    {
        $project = is_numeric($projectId) && (int) $projectId > 0
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find((int) $projectId)
            : null;
        $actor = auth()->user();

        $companyId = $project !== null
            ? (int) $project->company_id
            : ($actor instanceof User && $actor->company_id !== null ? (int) $actor->company_id : null);
        $branchId = $project !== null
            ? ($project->branch_id !== null ? (int) $project->branch_id : null)
            : ($actor instanceof User && $actor->branch_id !== null ? (int) $actor->branch_id : null);
        $hasBranchScope = $project !== null || ($actor instanceof User && $actor->company_id !== null);

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        if ($hasBranchScope) {
            if ($branchId !== null) {
                $query->where(static function (Builder $query) use ($branchId): void {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branchId);
                });
            } else {
                $query->whereNull('branch_id');
            }
        }
    }

    /**
     * Opsi RabItem proyek terpilih (tanpa proyek: kosong).
     * Tautan murni penelusuran; service memeriksa ulang
     * proyek yang sama sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function rabItemOptionsForProject(mixed $projectId): array
    {
        if (! is_numeric($projectId) || (int) $projectId <= 0) {
            return [];
        }

        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $projectId)
            ->orderBy('code')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (RabItem $item): array => [
                (int) $item->id => trim((string) $item->code).' — '.trim((string) $item->name),
            ])
            ->all();
    }
}
