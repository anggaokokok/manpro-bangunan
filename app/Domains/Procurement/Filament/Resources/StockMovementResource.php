<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\CreateStockMovement;
use App\Domains\Procurement\Filament\Resources\Pages\ListStockMovements;
use App\Domains\Procurement\Filament\Resources\Pages\ViewStockMovement;
use App\Domains\Procurement\Models\StockMovement;
use BackedEnum;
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
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource ledger stok: daftar/view movement dengan total
 * turunan `computedTotal()` dan kolom pool (proyek x material x
 * mata uang); halaman create hanya untuk movement KELUAR manual
 * lewat CreateStockMovement yang memanggil
 * StockService::issue (proyek mengecualikan Closed, material
 * aktif se-scope proyek, RabItem terfilter proyek). Mata uang
 * adalah input bebas yang divalidasi service terhadap kecukupan
 * pool (fallback yang diizinkan Interfaces bila select pool
 * tidak dipakai). Ledger append-only: tidak ada halaman edit
 * dan tidak ada aksi EditAction/DeleteAction generik.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau baris
 * level company (branch null). Jalur tulis strict di service.
 */
class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pengadaan & Gudang';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    protected static ?int $navigationSort = 4;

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
     * Petakan kode exception domain StockService menjadi error
     * field form agar kegagalan bisnis tampil sebagai validation
     * error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            'MATERIAL_NOT_USABLE' => 'material_id',
            'RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            'STOCK_INSUFFICIENT' => 'quantity',
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'movement_date',
            default => 'project_id',
        };

        return ValidationException::withMessages([
            $field => [static::domainExceptionTitle($e)],
        ]);
    }

    /**
     * Judul notifikasi manusiawi untuk kode exception domain
     * StockService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; movement stok tidak dapat dicatat.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'RAB_ITEM_NOT_USABLE' => 'Item RAB tidak dapat dipakai (terarsip atau berasal dari proyek lain).',
            'STOCK_INSUFFICIENT' => 'Saldo stok pool (proyek, material, mata uang) tidak mencukupi.',
            'PERIOD_CLOSED' => 'Periode bulan tanggal movement sudah Closed.',
            'PERIOD_NOT_DEFINED' => 'Periode bulan tanggal movement belum didefinisikan.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service stok.',
        };
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
            // Opsi hanya proyek tidak Closed dalam scope lenient
            // aktor (company aktor wajib; aktor terikat cabang
            // hanya proyek cabangnya sendiri atau level company;
            // platform tanpa filter scope). Service tetap memeriksa
            // ulang scope strict + Closed sebelum menulis apa pun.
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
        };

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $projectScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang movement mengikuti proyek.'),
                Select::make('material_id')
                    ->label('Material')
                    ->options(static function (Get $get): array {
                        $projectId = $get('project_id');

                        return static::materialOptionsForProject(
                            is_numeric($projectId) ? (int) $projectId : null,
                        );
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya material aktif yang se-scope dengan proyek terpilih.'),
                Select::make('rab_item_id')
                    ->label('Item RAB pekerjaan')
                    ->options(static function (Get $get): array {
                        $projectId = $get('project_id');

                        return static::rabItemOptionsForProject(
                            is_numeric($projectId) ? (int) $projectId : null,
                        );
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Wajib untuk keluar manual: hanya item RAB milik proyek terpilih.'),
                TextInput::make('currency_code')
                    ->label('Mata uang')
                    ->required()
                    ->helperText('Pool valuasi proyek x material x mata uang; service menolak bila saldo pool mata uang ini tidak mencukupi.'),
                DatePicker::make('movement_date')
                    ->label('Tanggal movement')
                    ->required()
                    ->helperText('Format Y-m-d; periode bulan tanggal ini wajib Open.'),
                TextInput::make('quantity')
                    ->label('Kuantitas keluar')
                    ->numeric()
                    ->required()
                    ->helperText('Harus lebih besar dari nol (skala 4) dan tidak melampaui saldo pool.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('material.code')
                    ->label('Material')
                    ->placeholder('-'),
                TextEntry::make('rabItem.code')
                    ->label('Item RAB (alokasi)')
                    ->placeholder('Umum'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('type')
                    ->label('Tipe movement')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        StockMovement::TYPE_IN => 'success',
                        StockMovement::TYPE_OUT => 'warning',
                        default => 'danger',
                    }),
                TextEntry::make('quantity')
                    ->label('Kuantitas')
                    ->numeric(4),
                TextEntry::make('unit_cost')
                    ->label('Harga satuan')
                    ->numeric(4),
                TextEntry::make('computed_total')
                    ->label('Total (turunan)')
                    ->state(static fn (StockMovement $record): string => $record->computedTotal())
                    ->numeric(2),
                TextEntry::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextEntry::make('movement_date')
                    ->label('Tanggal movement')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('source_type')
                    ->label('Tipe sumber')
                    ->placeholder('-'),
                TextEntry::make('source_id')
                    ->label('ID sumber')
                    ->placeholder('-'),
                TextEntry::make('purchase_order_line_id')
                    ->label('Baris PO')
                    ->placeholder('-'),
                TextEntry::make('goods_receipt_line_id')
                    ->label('Baris penerimaan')
                    ->placeholder('-'),
                TextEntry::make('createdBy.name')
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
                    ->searchable(),
                TextColumn::make('material.code')
                    ->label('Material')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('rabItem.code')
                    ->label('Item RAB')
                    ->placeholder('Umum')
                    ->searchable(),
                TextColumn::make('type')
                    ->label('Tipe')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        StockMovement::TYPE_IN => 'success',
                        StockMovement::TYPE_OUT => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('quantity')
                    ->label('Kuantitas')
                    ->numeric(4),
                TextColumn::make('unit_cost')
                    ->label('Harga satuan')
                    ->numeric(4),
                TextColumn::make('computed_total')
                    ->label('Total')
                    ->state(static fn (StockMovement $record): string => $record->computedTotal())
                    ->numeric(2),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('movement_date')
                    ->label('Tanggal movement')
                    ->date()
                    ->sortable(),
                TextColumn::make('source_type')
                    ->label('Sumber')
                    ->placeholder('-')
                    ->searchable(),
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

    public static function canUpdate(Model $record): bool
    {
        // Ledger append-only: tidak ada jalur ubah movement.
        return false;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListStockMovements::route('/'),
            'create' => CreateStockMovement::route('/create'),
            'view' => ViewStockMovement::route('/{record}'),
        ];
    }

    /**
     * Opsi material aktif untuk scope proyek terpilih: se-company
     * dengan proyek dan cabang kompatibel strict (bila proyek
     * terikat cabang, material wajib cabang yang sama) lewat
     * closure query; tanpa proyek terpilih, scope lenient aktor.
     * Material terarsip dikecualikan. Service tetap memeriksa ulang.
     *
     * @return array<int, string>
     */
    private static function materialOptionsForProject(?int $projectId): array
    {
        $query = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id');

        $project = $projectId !== null
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($projectId)
            : null;

        if ($project !== null) {
            $query->where('company_id', (int) $project->company_id);

            if ($project->branch_id !== null) {
                $query->where('branch_id', (int) $project->branch_id);
            }
        } else {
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
        }

        return $query->get()
            ->mapWithKeys(static fn (Material $material): array => [
                (int) $material->id => trim((string) $material->code).' — '.trim((string) $material->name),
            ])
            ->all();
    }

    /**
     * Opsi item RAB untuk proyek terpilih; tanpa proyek terpilih,
     * scope lenient aktor (se-company). Item RAB terarsip
     * dikecualikan. Service tetap memeriksa ulang semuanya.
     *
     * @return array<int, string>
     */
    private static function rabItemOptionsForProject(?int $projectId): array
    {
        $query = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->orderBy('id');

        if ($projectId !== null) {
            $query->where('project_id', $projectId);
        } else {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);
            }
        }

        return $query->get()
            ->mapWithKeys(static fn (RabItem $rabItem): array => [
                (int) $rabItem->id => trim((string) $rabItem->code).' — '.trim((string) $rabItem->name),
            ])
            ->all();
    }
}
