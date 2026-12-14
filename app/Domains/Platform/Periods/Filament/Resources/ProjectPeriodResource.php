<?php

namespace App\Domains\Platform\Periods\Filament\Resources;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Filament\Resources\Pages\CreateProjectPeriod;
use App\Domains\Platform\Periods\Filament\Resources\Pages\EditProjectPeriod;
use App\Domains\Platform\Periods\Filament\Resources\Pages\ListProjectPeriods;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Resource periode: CRUD definisi periode digerbang
 * platform.periods.manage, aksi "Kunci periode" digerbang khusus
 * platform.periods.lock lewat ProjectPeriodPolicy::lock dan hanya
 * memanggil PeriodLockService::lock. Field status dan locked_* sengaja
 * read-only (disabled) — tidak ada jalur mengubah/membuka kunci lewat
 * UI; satu-satunya jalan keluar dari Open adalah service.
 */
class ProjectPeriodResource extends Resource
{
    protected static ?string $model = ProjectPeriod::class;

    protected static string|UnitEnum|null $navigationGroup = 'Platform & Sistem';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 10;

    /**
     * Daftar mengikuti predikat ChecksCompanyBranch yang sama dengan
     * ProjectPeriodPolicy: aktor platform (company_id null) melihat
     * semua baris; aktor company-bound hanya company-nya, dan bila
     * terikat cabang hanya baris cabangnya.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $actor = auth()->user();

        if ($actor instanceof User && $actor->company_id !== null) {
            $query->where('company_id', (int) $actor->company_id);

            if ($actor->branch_id !== null) {
                $query->where('branch_id', (int) $actor->branch_id);
            }
        }

        return $query;
    }

    /**
     * Paksa scope mengikuti aktor terikat, apa pun isi form yang
     * disubmit (field terikat disabled tidak ikut dehidrasi): company
     * selalu company aktor, branch selalu branch aktor bila aktor
     * terikat cabang. Mencegah baris yang lolos policy create/viewAny
     * berpindah company/cabang lewat create/edit (pola Task 5).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forceScopeForBoundActor(array $data, User $actor): array
    {
        if ($actor->company_id !== null) {
            $data['company_id'] = (int) $actor->company_id;
        }

        if ($actor->branch_id !== null) {
            $data['branch_id'] = (int) $actor->branch_id;
        }

        return $data;
    }

    public static function form(Schema $schema): Schema
    {
        $actor = auth()->user();
        $isBoundActor = $actor instanceof User && $actor->company_id !== null;
        $isBranchBoundActor = $actor instanceof User && $actor->branch_id !== null;

        $companySelect = Select::make('company_id')
            ->relationship('company', 'name', function (Builder $query): Builder {
                $actor = auth()->user();

                if ($actor instanceof User && $actor->company_id !== null) {
                    $query->whereKey((int) $actor->company_id);
                }

                return $query;
            })
            ->searchable()
            ->preload();

        if ($isBoundActor) {
            $companySelect
                ->default((int) $actor->company_id)
                ->disabled()
                ->helperText('Otomatis mengikuti company Anda.');
        } else {
            $companySelect->required();
        }

        $branchSelect = Select::make('branch_id')
            ->relationship('branch', 'code', function (Builder $query): Builder {
                $actor = auth()->user();

                if ($actor instanceof User && $actor->company_id !== null) {
                    $query->where('company_id', (int) $actor->company_id);

                    if ($actor->branch_id !== null) {
                        $query->whereKey((int) $actor->branch_id);
                    }
                }

                return $query;
            })
            ->nullable()
            ->helperText('Kosong = periode level company.')
            ->searchable()
            ->preload();

        if ($isBranchBoundActor) {
            $branchSelect
                ->default((int) $actor->branch_id)
                ->disabled()
                ->helperText('Otomatis mengikuti cabang Anda.');
        }

        return $schema
            ->components([
                $companySelect,
                $branchSelect,
                TextInput::make('project_id')
                    ->numeric()
                    ->nullable()
                    ->helperText('Kosongkan bila periode bukan per proyek.')
                    ->label('Project ID'),
                TextInput::make('year')
                    ->numeric()
                    ->required()
                    ->minValue(2000)
                    ->maxValue(2100),
                TextInput::make('month')
                    ->numeric()
                    ->required()
                    ->minValue(1)
                    ->maxValue(12),
                Select::make('status')
                    ->options([
                        ProjectPeriod::STATUS_OPEN => ProjectPeriod::STATUS_OPEN,
                        ProjectPeriod::STATUS_CLOSED => ProjectPeriod::STATUS_CLOSED,
                    ])
                    ->default(ProjectPeriod::STATUS_OPEN)
                    ->disabled()
                    ->helperText('Hanya berubah lewat aksi Kunci periode; tidak dapat dibuka kembali dari sini.'),
                DateTimePicker::make('locked_at')
                    ->disabled(),
                TextInput::make('locked_by')
                    ->numeric()
                    ->disabled()
                    ->label('Locked by (ID user)'),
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
                    ->placeholder('Semua cabang')
                    ->searchable(),
                TextColumn::make('project_id')
                    ->label('Project ID')
                    ->placeholder('Semua proyek')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('year')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('month')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => $state === ProjectPeriod::STATUS_OPEN ? 'success' : 'danger'),
                TextColumn::make('locked_at')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('lockedBy.name')
                    ->label('Locked by')
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                Action::make('lock')
                    ->label('Kunci periode')
                    ->requiresConfirmation()
                    ->visible(static function (ProjectPeriod $record): bool {
                        $user = auth()->user();

                        return $record->status === ProjectPeriod::STATUS_OPEN
                            && $user instanceof User
                            && $user->can('lock', $record);
                    })
                    ->action(static function (ProjectPeriod $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('lock', $record)) {
                            abort(403);
                        }

                        try {
                            app(PeriodLockService::class)->lock((int) $record->getKey(), (int) $actor->getAuthIdentifier());
                            Notification::make()
                                ->title('Periode berhasil dikunci.')
                                ->success()
                                ->send();
                        } catch (DomainException $e) {
                            Notification::make()
                                ->title($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                // Periode Closed immutable lewat UI (selaras policy
                // update/delete yang hanya mengizinkan status Open pada
                // proyek yang belum Closed): aksi tidak ditampilkan
                // sama sekali untuk baris Closed/periode proyek Closed.
                EditAction::make()
                    ->visible(static function (ProjectPeriod $record): bool {
                        $user = auth()->user();

                        return $record->status === ProjectPeriod::STATUS_OPEN
                            && $user instanceof User
                            && $user->can('update', $record);
                    }),
                DeleteAction::make()
                    ->visible(static function (ProjectPeriod $record): bool {
                        $user = auth()->user();

                        return $record->status === ProjectPeriod::STATUS_OPEN
                            && $user instanceof User
                            && $user->can('delete', $record);
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListProjectPeriods::route('/'),
            'create' => CreateProjectPeriod::route('/create'),
            'edit' => EditProjectPeriod::route('/{record}/edit'),
        ];
    }
}
