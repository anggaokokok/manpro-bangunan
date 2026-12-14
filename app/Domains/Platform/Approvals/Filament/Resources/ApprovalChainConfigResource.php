<?php

namespace App\Domains\Platform\Approvals\Filament\Resources;

use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\CreateApprovalChainConfig;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\EditApprovalChainConfig;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\ListApprovalChainConfigs;
use App\Domains\Platform\Approvals\Models\ApprovalChainConfig;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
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
 * Resource konfigurasi rantai persetujuan per company/branch/
 * subject_key. Mengubah konfigurasi tidak menulis ulang pengajuan
 * yang sedang berjalan (step sudah disnapshot saat submit).
 * branch_key adalah kolom turunan hook model — tidak ada di form.
 */
class ApprovalChainConfigResource extends Resource
{
    protected static ?string $model = ApprovalChainConfig::class;

    protected static string|UnitEnum|null $navigationGroup = 'Platform & Sistem';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?int $navigationSort = 6;

    /**
     * Daftar mengikuti predikat ChecksCompanyBranch yang sama dengan
     * policy: aktor platform melihat semua; aktor company-bound
     * hanya company-nya, dan bila terikat cabang hanya cabangnya.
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
     * Paksa scope mengikuti aktor terikat, apa pun isi form (field
     * terikat disabled tidak ikut dehidrasi) — pola Task 5/6.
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
            ->helperText('Kosong = berlaku untuk seluruh company.')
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
                TextInput::make('subject_key')
                    ->label('Subject key')
                    ->required()
                    ->maxLength(255)
                    ->helperText("Mis. 'document_attachment'."),
                Repeater::make('steps')
                    ->label('Langkah rantai (berurutan)')
                    ->schema([
                        Select::make('role')
                            ->label('Peran')
                            ->options(static fn (): array => Role::query()
                                ->orderBy('name')
                                ->pluck('name', 'name')
                                ->all())
                            ->required()
                            ->searchable(),
                        TextInput::make('label')
                            ->label('Label')
                            ->maxLength(255)
                            ->helperText('Kosong = nama peran.'),
                    ])
                    ->required()
                    ->minItems(1)
                    ->reorderable()
                    ->columns(2),
                Toggle::make('is_active')
                    ->label('Aktif')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('Company')
                    ->sortable(),
                TextColumn::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Semua cabang')
                    ->searchable(),
                TextColumn::make('subject_key')
                    ->label('Subject key')
                    ->searchable()
                    ->sortable(),
                // numeric() lebih dulu: keduanya menulis formatter
                // state yang sama — formatter kustom terakhir wajib
                // menang dan mengembalikan string, bukan int/array.
                TextColumn::make('steps')
                    ->label('Jumlah langkah')
                    ->numeric()
                    ->formatStateUsing(static fn (mixed $state): string => (string) (is_array($state) ? count($state) : 0)),
                IconColumn::make('is_active')
                    ->label('Aktif')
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
                // Digerbang policy resource (approvals.config.manage
                // + scope) oleh Filament.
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
            'index' => ListApprovalChainConfigs::route('/'),
            'create' => CreateApprovalChainConfig::route('/create'),
            'edit' => EditApprovalChainConfig::route('/{record}/edit'),
        ];
    }
}
