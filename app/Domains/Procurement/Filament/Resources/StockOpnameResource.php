<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\CreateStockOpname;
use App\Domains\Procurement\Filament\Resources\Pages\EditStockOpname;
use App\Domains\Procurement\Filament\Resources\Pages\ListStockOpnames;
use App\Domains\Procurement\Filament\Resources\Pages\ViewStockOpname;
use App\Domains\Procurement\Models\StockOpname;
use BackedEnum;
use DomainException;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource opname gudang: opname Draft per proyek (select proyek
 * terbuka via closure; repeater baris per pool material/mata uang
 * — Item RAB hanya atribusi), difinalisasi dari halaman view lewat aksi
 * `finalize` yang memanggil StockOpnameService — adjustment stok
 * terbit hanya pada finalize di service. Edit Draft hanya
 * mengganti baris lewat `replaceLines`; header tampil disabled
 * pada edit karena service tidak mengubahnya lewat jalur itu.
 * Tidak ada aksi approve: opname stok bukan subjek
 * ApprovalService.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan bila
 * terikat cabang hanya baris branch-nya sendiri atau baris level
 * company (branch null). Jalur tulis strict di service/policy.
 * Tidak ada permukaan delete (policy delete selalu false).
 */
class StockOpnameResource extends Resource
{
    protected static ?string $model = StockOpname::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pengadaan & Gudang';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?int $navigationSort = 6;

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
     * Petakan kode exception domain StockOpnameService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED', 'STOCK_OPNAME_ALREADY_OPEN' => 'project_id',
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'opname_date',
            'STOCK_OPNAME_NOT_DRAFT' => 'status',
            default => 'lines',
        };

        return ValidationException::withMessages([
            $field => [static::domainExceptionTitle($e)],
        ]);
    }

    /**
     * Judul notifikasi manusiawi untuk kode exception domain
     * StockOpnameService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; opname tidak dapat dibuat/diubah/difinalisasi.',
            'STOCK_OPNAME_ALREADY_OPEN' => 'Masih ada opname Draft terbuka untuk proyek ini; finalisasi opname tersebut terlebih dahulu.',
            'PERIOD_CLOSED' => 'Periode tanggal opname sudah Closed.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal opname belum terdefinisi.',
            'STOCK_OPNAME_NOT_DRAFT' => 'Opname hanya dapat diubah/difinalisasi dari status Draft.',
            'STOCK_OPNAME_NO_LINES' => 'Opname wajib memiliki minimal satu baris untuk difinalisasi.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai untuk opname baru (tidak ada, terarsip, nonaktif, atau di luar scope proyek).',
            'RAB_ITEM_NOT_USABLE' => 'Item RAB tidak valid untuk proyek ini atau sudah terarsip.',
            'STOCK_OPNAME_LINE_DUPLICATE' => 'Pool material/mata uang yang sama hanya boleh satu baris per opname.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service opname.',
        };
    }

    /**
     * Petakan state repeater form `lines` menjadi daftar baris
     * bentuk service (dipakai halaman create dan edit).
     *
     * @return list<array<string, mixed>>
     */
    public static function mapFormLines(mixed $rawLines): array
    {
        if (! is_array($rawLines)) {
            return [];
        }

        $lines = [];

        foreach (array_values($rawLines) as $item) {
            if (! is_array($item)) {
                $lines[] = $item;

                continue;
            }

            $lines[] = [
                'material_id' => isset($item['material_id']) && $item['material_id'] !== '' ? $item['material_id'] : null,
                'rab_item_id' => isset($item['rab_item_id']) && $item['rab_item_id'] !== '' ? $item['rab_item_id'] : null,
                'currency_code' => $item['currency_code'] ?? null,
                'counted_quantity' => $item['counted_quantity'] ?? null,
            ];
        }

        return $lines;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->options(static fn (): array => static::projectOptions())
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->disabledOn('edit')
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Satu opname Draft terbuka per proyek pada satu waktu.'),
                DatePicker::make('opname_date')
                    ->label('Tanggal opname')
                    ->required()
                    ->disabledOn('edit')
                    ->helperText('Format Y-m-d. Periode bulan tanggal ini wajib Open saat finalize.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
                    ->disabledOn('edit'),
                Repeater::make('lines')
                    ->label('Baris hitung fisik')
                    ->schema([
                        Select::make('material_id')
                            ->label('Material')
                            ->options(static fn (): array => static::materialOptions())
                            ->required()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya material aktif yang dapat dipakai se-scope proyek.'),
                        Select::make('rab_item_id')
                            ->label('Item RAB (opsional)')
                            ->options(static function ($get): array {
                                $projectId = $get('../../project_id');

                                if ($projectId === null || $projectId === '') {
                                    $projectId = $get('project_id');
                                }

                                return static::rabItemOptions(
                                    is_numeric($projectId) ? (int) $projectId : null,
                                );
                            })
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya jejak atribusi; hitung fisik selalu per pool proyek × material × mata uang.'),
                        TextInput::make('currency_code')
                            ->label('Mata uang pool')
                            ->required()
                            ->maxLength(16)
                            ->helperText('Kode mata uang pool yang dihitung, mis. IDR atau USD.'),
                        TextInput::make('counted_quantity')
                            ->label('Qty hitung fisik')
                            ->numeric()
                            ->required()
                            ->helperText('Hasil hitung fisik, harus nol atau lebih (skala 4).'),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->required()
                    ->minItems(1)
                    ->defaultItems(1),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        StockOpname::STATUS_FINALIZED => 'success',
                        default => 'warning',
                    }),
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('opname_date')
                    ->label('Tanggal opname')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('finalizer.name')
                    ->label('Difinalisasi oleh')
                    ->placeholder('-'),
                TextEntry::make('finalized_at')
                    ->label('Difinalisasi pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('lines')
                    ->label('Baris hitung fisik')
                    ->schema([
                        TextEntry::make('material.code')
                            ->label('Material')
                            ->placeholder('-'),
                        TextEntry::make('material.name')
                            ->label('Nama material')
                            ->placeholder('-'),
                        TextEntry::make('rabItem.code')
                            ->label('Item RAB (atribusi)')
                            ->placeholder('-'),
                        TextEntry::make('currency_code')
                            ->label('Mata uang')
                            ->placeholder('-'),
                        TextEntry::make('counted_quantity')
                            ->label('Qty hitung')
                            ->numeric(4),
                        TextEntry::make('system_quantity')
                            ->label('Qty sistem')
                            ->numeric(4),
                    ])
                    ->columnSpanFull(),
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
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        StockOpname::STATUS_FINALIZED => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('opname_date')
                    ->label('Tanggal opname')
                    ->date()
                    ->sortable(),
                TextColumn::make('finalizer.name')
                    ->label('Difinalisasi oleh')
                    ->placeholder('-'),
                TextColumn::make('finalized_at')
                    ->label('Difinalisasi pada')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable(),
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
                EditAction::make()
                    ->visible(static function (StockOpname $record): bool {
                        $user = auth()->user();

                        return $record->status === StockOpname::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    }),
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

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListStockOpnames::route('/'),
            'create' => CreateStockOpname::route('/create'),
            'view' => ViewStockOpname::route('/{record}'),
            'edit' => EditStockOpname::route('/{record}/edit'),
        ];
    }

    /**
     * Opsi proyek terbuka dalam scope lenient aktor (company aktor
     * wajib; aktor terikat cabang hanya proyek cabangnya sendiri
     * atau level company; platform tanpa filter scope). Proyek
     * terarsip dan Closed dikecualikan. Service tetap memeriksa
     * ulang scope strict/Closed sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function projectOptions(): array
    {
        $query = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('projects.deleted_at')
            ->where('status', '!=', Project::STATUS_CLOSED)
            ->orderBy('id');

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

        return $query->get()
            ->mapWithKeys(static fn (Project $project): array => [
                (int) $project->id => trim((string) ($project->code ?? 'PRJ'))
                    .' ('.trim((string) $project->status).')',
            ])
            ->all();
    }

    /**
     * Opsi material aktif dalam scope lenient aktor untuk repeater.
     * Material terarsip/nonaktif dikecualikan; service tetap
     * memeriksa ulang usability material sebelum menulis apa pun.
     *
     * @return array<int, string>
     */
    private static function materialOptions(): array
    {
        $query = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('materials.deleted_at')
            ->where('is_active', true)
            ->orderBy('id');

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

        return $query->get()
            ->mapWithKeys(static fn (Material $material): array => [
                (int) $material->id => trim((string) ($material->code ?? 'MAT'))
                    .' — '.trim((string) ($material->name ?? '')),
            ])
            ->all();
    }

    /**
     * Opsi RabItem proyek terpilih (beserta kode/namanya) untuk
     * repeater. RabItem terarsip dikecualikan. Service tetap
     * memeriksa ulang kepemilikan RabItem sebelum menulis apa pun.
     *
     * @return array<int, string>
     */
    private static function rabItemOptions(?int $projectId): array
    {
        if ($projectId === null) {
            return [];
        }

        $query = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $projectId)
            ->orderBy('id');

        return $query->get()
            ->mapWithKeys(static fn (RabItem $rabItem): array => [
                (int) $rabItem->id => trim((string) ($rabItem->code ?? 'RAB'))
                    .' — '.trim((string) ($rabItem->name ?? '')),
            ])
            ->all();
    }
}
