<?php

namespace App\Domains\Master\Filament\Resources;

use App\Domains\Master\Filament\Resources\Pages\CreateSubcontractor;
use App\Domains\Master\Filament\Resources\Pages\EditSubcontractor;
use App\Domains\Master\Filament\Resources\Pages\ListSubcontractors;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyScopedUniqueRule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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
 * Resource master Subcontractor: CRUD digerbang permission master.* lewat
 * policy model; aksi hapus Filament memicu soft-delete (arsip).
 * restore/forceDelete bukan permission Tahap 1 — tidak ada jalur
 * hapus fisik; arsip dipulihkan lewat is_active/query withTrashed.
 * Daftar mengikuti predikat ChecksCompanyBranch yang sama dengan
 * policy: aktor company-bound hanya company-nya, aktor terikat
 * cabang hanya baris cabangnya.
 */
class SubcontractorResource extends Resource
{
    protected static ?string $model = Subcontractor::class;

    protected static string|UnitEnum|null $navigationGroup = 'Master Data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 3;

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
     * disubmit (field terikat disabled tidak ikut dehidrasi): company
     * selalu company aktor, branch selalu branch aktor bila aktor
     * terikat cabang. Mencegah baris berpindah company/cabang lewat
     * create/edit (pola Task 6).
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
                TextInput::make('code')
                    ->required()
                    ->maxLength(255)
                    ->unique(table: 'subcontractors', column: 'code', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope()),
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Textarea::make('address')
                    ->nullable()
                    ->maxLength(255)
                    ->columnSpanFull(),
                TextInput::make('contact_name')
                    ->nullable()
                    ->maxLength(255),
                TextInput::make('contact_phone')
                    ->nullable()
                    ->maxLength(255),
                TextInput::make('specialization')
                    ->nullable()
                    ->maxLength(255),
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
                TextColumn::make('code')
                    ->searchable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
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
            'index' => ListSubcontractors::route('/'),
            'create' => CreateSubcontractor::route('/create'),
            'edit' => EditSubcontractor::route('/{record}/edit'),
        ];
    }
}
