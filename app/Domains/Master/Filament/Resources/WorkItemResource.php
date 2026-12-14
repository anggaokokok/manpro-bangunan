<?php

namespace App\Domains\Master\Filament\Resources;

use App\Domains\Master\Filament\Resources\Pages\CreateWorkItem;
use App\Domains\Master\Filament\Resources\Pages\EditWorkItem;
use App\Domains\Master\Filament\Resources\Pages\ListWorkItems;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Platform\Support\CompanyScopedUniqueRule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
 * Resource master WorkItem: template item pekerjaan di luar proyek.
 * CRUD digerbang permission master.work-items.* lewat policy model;
 * aksi hapus Filament memicu soft-delete (arsip).
 *
 * Baris AHSP dikelola lewat repeater relasi ahspLines (name,
 * coefficient, unit, unit_price); unit_price didenominasi
 * currency_code milik WorkItem ini. Harga satuan total template
 * dibaca lewat WorkItem::ahspUnitPrice().
 */
class WorkItemResource extends Resource
{
    protected static ?string $model = WorkItem::class;

    protected static string|UnitEnum|null $navigationGroup = 'Master Data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return array<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'code'];
    }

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

        $scopeLookup = static function (Builder $query): Builder {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);

                if ($actor->branch_id !== null) {
                    $query->where('branch_id', (int) $actor->branch_id);
                }
            }

            return $query;
        };

        return $schema
            ->components([
                $companySelect,
                $branchSelect,
                TextInput::make('code')
                    ->required()
                    ->maxLength(255)
                    ->unique(table: 'work_items', column: 'code', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope()),
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Select::make('unit_id')
                    ->relationship('unit', 'name', $scopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                Select::make('category_id')
                    ->relationship('category', 'name', $scopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                TextInput::make('currency_code')
                    ->label('Mata uang harga AHSP')
                    ->default('IDR')
                    ->required()
                    ->maxLength(255)
                    ->helperText('Denominasi unit_price baris AHSP template ini (default IDR).'),
                Textarea::make('specification')
                    ->nullable()
                    ->columnSpanFull(),
                Toggle::make('is_active')
                    ->required(),
                Repeater::make('ahspLines')
                    ->label('Baris AHSP')
                    ->relationship()
                    ->schema([
                        TextInput::make('name')
                            ->label('Komponen')
                            ->required()
                            ->maxLength(255)
                            ->columnSpan(2),
                        TextInput::make('coefficient')
                            ->label('Koefisien')
                            ->numeric()
                            ->required(),
                        Select::make('unit_id')
                            ->label('Satuan')
                            ->relationship('unit', 'name', $scopeLookup)
                            ->required()
                            ->searchable()
                            ->preload(),
                        TextInput::make('unit_price')
                            ->label('Harga satuan')
                            ->numeric()
                            ->required(),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->reorderable(),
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
                TextColumn::make('code')
                    ->searchable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('unit.name')
                    ->label('Unit')
                    ->searchable(),
                TextColumn::make('category.name')
                    ->label('Kategori')
                    ->searchable(),
                TextColumn::make('currency_code')
                    ->label('Mata uang')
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
            'index' => ListWorkItems::route('/'),
            'create' => CreateWorkItem::route('/create'),
            'edit' => EditWorkItem::route('/{record}/edit'),
        ];
    }
}
