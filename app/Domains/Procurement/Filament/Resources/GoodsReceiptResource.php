<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\CreateGoodsReceipt;
use App\Domains\Procurement\Filament\Resources\Pages\EditGoodsReceipt;
use App\Domains\Procurement\Filament\Resources\Pages\ListGoodsReceipts;
use App\Domains\Procurement\Filament\Resources\Pages\ViewGoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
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
 * Resource penerimaan barang: penerimaan Draft dari PO material
 * (select PO material proyek terbuka via closure; repeater baris
 * per baris PO terpilih), dikonfirmasi dari halaman view lewat
 * aksi `attach_delivery_note` dan `confirm` yang memanggil
 * GoodsReceiptService — stok masuk hanya pada confirm di service.
 * Edit Draft hanya mengganti baris lewat `replaceLines`; header
 * tampil disabled pada edit karena service tidak mengubahnya
 * lewat jalur itu. Tidak ada aksi approve: penerimaan bukan
 * subjek ApprovalService.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan bila
 * terikat cabang hanya baris branch-nya sendiri atau baris level
 * company (branch null). Jalur tulis strict di service/policy.
 * Tidak ada permukaan delete (policy delete selalu false).
 */
class GoodsReceiptResource extends Resource
{
    protected static ?string $model = GoodsReceipt::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pengadaan & Gudang';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'number';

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
     * Petakan kode exception domain GoodsReceiptService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED', 'GOODS_RECEIPT_REQUIRES_MATERIAL_PO', 'PURCHASE_ORDER_NOT_ISSUED' => 'purchase_order_id',
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'received_date',
            'GOODS_RECEIPT_NOT_DRAFT', 'DELIVERY_NOTE_REQUIRED' => 'status',
            default => 'lines',
        };

        return ValidationException::withMessages([
            $field => [static::domainExceptionTitle($e)],
        ]);
    }

    /**
     * Judul notifikasi manusiawi untuk kode exception domain
     * GoodsReceiptService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; penerimaan tidak dapat dibuat/diubah/dikonfirmasi.',
            'GOODS_RECEIPT_REQUIRES_MATERIAL_PO' => 'Penerimaan barang hanya untuk PO material; PO subkontraktor memakai sertifikasi.',
            'PURCHASE_ORDER_NOT_ISSUED' => 'PO belum Issued sehingga penerimaan tidak dapat dikonfirmasi.',
            'PERIOD_CLOSED' => 'Periode tanggal penerimaan sudah Closed.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal penerimaan belum terdefinisi.',
            'DELIVERY_NOTE_REQUIRED' => 'Penerimaan wajib memiliki surat jalan yang telah diajukan sebelum confirm.',
            'GOODS_RECEIPT_NOT_DRAFT' => 'Penerimaan hanya dapat diubah/dikonfirmasi dari status Draft.',
            'GOODS_RECEIPT_NO_LINES' => 'Penerimaan wajib memiliki minimal satu baris.',
            'GOODS_RECEIPT_LINE_OUT_OF_SCOPE' => 'Baris PO tidak valid untuk PO ini atau duplikat dalam payload.',
            'GOODS_RECEIPT_EXCEEDS_PO_QUANTITY' => 'Kumulatif penerimaan melebihi kuantitas PO.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service penerimaan.',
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
                'purchase_order_line_id' => isset($item['purchase_order_line_id']) && $item['purchase_order_line_id'] !== '' ? $item['purchase_order_line_id'] : null,
                'quantity' => $item['quantity'] ?? null,
            ];
        }

        return $lines;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('purchase_order_id')
                    ->label('PO material')
                    ->options(static fn (): array => static::purchaseOrderOptions())
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->disabledOn('edit')
                    ->helperText('Hanya PO material untuk proyek yang belum Closed di scope Anda. Penerimaan Draft boleh disiapkan mendahului PO terbit; confirm menuntut PO Issued.'),
                DatePicker::make('received_date')
                    ->label('Tanggal terima')
                    ->required()
                    ->disabledOn('edit')
                    ->helperText('Format Y-m-d. Periode bulan tanggal ini wajib Open saat confirm.'),
                TextInput::make('delivery_note_no')
                    ->label('Nomor surat jalan supplier (opsional)')
                    ->nullable()
                    ->maxLength(255)
                    ->disabledOn('edit')
                    ->helperText('Nomor eksternal pada surat jalan; berkasnya dilampirkan dari halaman view lewat aksi surat jalan.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
                    ->disabledOn('edit'),
                Repeater::make('lines')
                    ->label('Baris penerimaan')
                    ->schema([
                        Select::make('purchase_order_line_id')
                            ->label('Baris PO')
                            ->options(static function ($get): array {
                                $purchaseOrderId = $get('../../purchase_order_id');

                                if ($purchaseOrderId === null || $purchaseOrderId === '') {
                                    $purchaseOrderId = $get('purchase_order_id');
                                }

                                return static::purchaseOrderLineOptions(
                                    is_numeric($purchaseOrderId) ? (int) $purchaseOrderId : null,
                                );
                            })
                            ->required()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya baris dari PO terpilih. Harga dan material selalu dibaca dari baris PO.'),
                        TextInput::make('quantity')
                            ->label('Kuantitas diterima')
                            ->numeric()
                            ->required()
                            ->helperText('Harus lebih besar dari nol (skala 4). Kumulatif penerimaan Confirmed tidak boleh melampaui kuantitas PO.'),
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
                TextEntry::make('number')
                    ->label('Nomor penerimaan')
                    ->placeholder('Belum terkonfirmasi'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        GoodsReceipt::STATUS_CONFIRMED => 'success',
                        default => 'warning',
                    }),
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('purchaseOrder.number')
                    ->label('PO')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('received_date')
                    ->label('Tanggal terima')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('delivery_note_no')
                    ->label('Nomor surat jalan')
                    ->placeholder('-'),
                TextEntry::make('confirmer.name')
                    ->label('Dikonfirmasi oleh')
                    ->placeholder('-'),
                TextEntry::make('confirmed_at')
                    ->label('Dikonfirmasi pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('lines')
                    ->label('Baris penerimaan')
                    ->schema([
                        TextEntry::make('purchaseOrderLine.material.code')
                            ->label('Material')
                            ->placeholder('-'),
                        TextEntry::make('purchaseOrderLine.material.name')
                            ->label('Nama material')
                            ->placeholder('-'),
                        TextEntry::make('quantity')
                            ->label('Qty diterima')
                            ->numeric(4),
                        TextEntry::make('purchaseOrderLine.quantity')
                            ->label('Qty PO')
                            ->numeric(4),
                    ])
                    ->columnSpanFull(),
                RepeatableEntry::make('deliveryNotes')
                    ->label('Surat jalan')
                    ->schema([
                        TextEntry::make('register_number')
                            ->label('Nomor register')
                            ->placeholder('-'),
                        TextEntry::make('revision_number')
                            ->label('Revisi')
                            ->numeric()
                            ->placeholder('-'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('original_name')
                            ->label('Nama file')
                            ->placeholder('-'),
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
                TextColumn::make('number')
                    ->label('Nomor penerimaan')
                    ->placeholder('Belum terkonfirmasi')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('purchaseOrder.number')
                    ->label('PO')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        GoodsReceipt::STATUS_CONFIRMED => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('received_date')
                    ->label('Tanggal terima')
                    ->date()
                    ->sortable(),
                TextColumn::make('delivery_note_no')
                    ->label('Nomor surat jalan')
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
                EditAction::make()
                    ->visible(static function (GoodsReceipt $record): bool {
                        $user = auth()->user();

                        return $record->status === GoodsReceipt::STATUS_DRAFT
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
            'index' => ListGoodsReceipts::route('/'),
            'create' => CreateGoodsReceipt::route('/create'),
            'view' => ViewGoodsReceipt::route('/{record}'),
            'edit' => EditGoodsReceipt::route('/{record}/edit'),
        ];
    }

    /**
     * Opsi PO material untuk proyek terbuka dalam scope lenient
     * aktor (company aktor wajib; aktor terikat cabang hanya PO
     * cabangnya sendiri atau level company; platform tanpa filter
     * scope). PO terarsip dan proyek Closed dikecualikan. Service
     * tetap memeriksa ulang scope strict/Closed/type sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function purchaseOrderOptions(): array
    {
        $query = PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('purchase_orders.deleted_at')
            ->where('type', PurchaseOrder::TYPE_MATERIAL)
            ->whereHas('project', static function (Builder $query): void {
                $query->where('status', '!=', Project::STATUS_CLOSED);
            })
            ->with('project')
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
            ->mapWithKeys(static fn (PurchaseOrder $purchaseOrder): array => [
                (int) $purchaseOrder->id => trim((string) ($purchaseOrder->number ?? 'PO #'.(int) $purchaseOrder->id))
                    .' — '.trim((string) ($purchaseOrder->project?->code ?? 'PRJ'))
                    .' ('.trim((string) $purchaseOrder->status).')',
            ])
            ->all();
    }

    /**
     * Opsi baris PO terpilih (beserta materialnya) untuk repeater.
     * Baris terarsip dikecualikan. Service tetap memeriksa ulang
     * kepemilikan baris sebelum menulis apa pun.
     *
     * @return array<int, string>
     */
    private static function purchaseOrderLineOptions(?int $purchaseOrderId): array
    {
        if ($purchaseOrderId === null) {
            return [];
        }

        $query = PurchaseOrderLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('purchase_order_id', $purchaseOrderId)
            ->with('material')
            ->orderBy('id');

        return $query->get()
            ->mapWithKeys(static function (PurchaseOrderLine $line): array {
                $material = $line->material;
                $label = $material !== null
                    ? trim((string) $material->code).' — '.trim((string) $material->name)
                    : 'Baris #'.(int) $line->id;

                return [
                    (int) $line->id => $label.' (qty '.trim((string) $line->quantity).')',
                ];
            })
            ->all();
    }
}
