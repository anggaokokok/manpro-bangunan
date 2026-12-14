<?php

namespace App\Domains\Master\Filament\Resources;

use App\Domains\Master\Filament\Resources\Pages\CreateUnit;
use App\Domains\Master\Filament\Resources\Pages\EditUnit;
use App\Domains\Master\Filament\Resources\Pages\ListUnits;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyScopedUniqueRule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Resource master Unit: CRUD digerbang permission master.units.* lewat
 * policy model; aksi hapus Filament memicu soft-delete (arsip).
 * Daftar mengikuti predikat ChecksCompanyBranch yang sama dengan
 * policy (pola Task 9 lengkap).
 */
class UnitResource extends Resource
{
    protected static ?string $model = Unit::class;

    protected static string|UnitEnum|null $navigationGroup = 'Master Data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'name';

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
     * disubmit (field terikat disabled tidak ikut dehidrasi).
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
            ->helperText('Kosong = level company (semua cabang).')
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
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('symbol')
                    ->required()
                    ->maxLength(255)
                    ->unique(table: 'units', column: 'symbol', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope()),
                Toggle::make('is_active')
                    ->required(),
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
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('symbol')
                    ->searchable(),
                IconColumn::make('is_active')
                    ->boolean(),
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
                EditAction::make(),
                DeleteAction::make(),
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
            'index' => ListUnits::route('/'),
            'create' => CreateUnit::route('/create'),
            'edit' => EditUnit::route('/{record}/edit'),
        ];
    }
}
