<?php

namespace App\Domains\Master\Filament\Resources;

use App\Domains\Master\Filament\Resources\Pages\CreateMaterial;
use App\Domains\Master\Filament\Resources\Pages\EditMaterial;
use App\Domains\Master\Filament\Resources\Pages\ListMaterials;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Master\Policies\MaterialPolicy;
use App\Domains\Master\Services\MaterialService;
use App\Domains\Platform\Support\CompanyScopedUniqueRule;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Resource master Material: CRUD biasa digerbang permission
 * master.materials.* lewat policy model; aksi hapus Filament memicu
 * soft-delete (arsip).
 *
 * Klasifikasi is_critical tidak pernah menjadi field form biasa yang
 * dapat diubah lewat edit: field hanya tampil pada create (wajib,
 * tanpa nilai bawaan) dan pembuatan berjalan lewat
 * CreateMaterial::handleRecordCreation -> MaterialService::createMaterial
 * sebagai satu-satunya pembuat. Perubahan flag hanya lewat aksi
 * "Tandai kritis/non-kritis" yang memanggil updateCriticality dan hanya
 * terlihat bagi aktor yang lolos MaterialPolicy::updateCriticality
 * secara langsung (bukan Gate::before).
 */
class MaterialResource extends Resource
{
    protected static ?string $model = Material::class;

    protected static string|UnitEnum|null $navigationGroup = 'Master Data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 8;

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
                    ->unique(table: 'materials', column: 'code', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope()),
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
                Textarea::make('specification')
                    ->nullable()
                    ->maxLength(1000)
                    ->columnSpanFull(),
                Select::make('is_critical')
                    ->label('Klasifikasi kritis')
                    ->options([
                        1 => 'Kritis',
                        0 => 'Non-kritis',
                    ])
                    ->visibleOn('create')
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->helperText('Kritis atau non-kritis wajib dipilih secara eksplisit; tidak ada nilai bawaan.'),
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
                TextColumn::make('unit.name')
                    ->label('Unit')
                    ->searchable(),
                TextColumn::make('category.name')
                    ->label('Kategori')
                    ->searchable(),
                IconColumn::make('is_critical')
                    ->label('Kritis')
                    ->boolean(),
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
                Action::make('toggleCriticality')
                    ->label('Tandai kritis/non-kritis')
                    ->requiresConfirmation()
                    ->visible(static function (Material $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && (new MaterialPolicy)->updateCriticality($user, $record);
                    })
                    ->action(static function (Material $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User) {
                            abort(403);
                        }

                        try {
                            app(MaterialService::class)->updateCriticality(
                                (int) $record->getKey(),
                                ! $record->is_critical,
                                $actor,
                            );
                            Notification::make()
                                ->title('Klasifikasi kritis material berhasil diperbarui.')
                                ->success()
                                ->send();
                        } catch (AuthorizationException) {
                            abort(403);
                        }
                    }),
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
            'index' => ListMaterials::route('/'),
            'create' => CreateMaterial::route('/create'),
            'edit' => EditMaterial::route('/{record}/edit'),
        ];
    }
}
