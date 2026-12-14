<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\CreatePurchaseOrder;
use App\Domains\Procurement\Filament\Resources\Pages\EditPurchaseOrder;
use App\Domains\Procurement\Filament\Resources\Pages\ListPurchaseOrders;
use App\Domains\Procurement\Filament\Resources\Pages\ViewPurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use App\Domains\Procurement\Services\PurchaseOrderService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource PO material dan subkon: pesanan Draft tanpa nomor,
 * diterbitkan lewat aksi `issue` (nomor P-12 + snapshot kurs
 * di service) dan dibatalkan lewat aksi `cancel` pada tabel
 * dan halaman view (Task 4; keduanya gated status +
 * permission update, service memeriksa ulang semuanya).
 *
 * Pola form dua-jenis (Task 5): satu form create/edit dengan
 * pemilih `type` (live, default material, disabled pada edit)
 * — blok supplier + baris material/MRQ hanya untuk material,
 * blok subkontraktor + `rab_item_id` wajib per baris hanya
 * untuk subkon. Pembuatan subkon berjalan lewat
 * CreatePurchaseOrder yang memanggil
 * PurchaseOrderService::createSubcontractorDraft (bukan
 * halaman create khusus); halaman edit hanya untuk Draft dan
 * memanggil updateDraftLines berdasar type tersimpan (header
 * terpilih + seluruh baris), menampilkan total turunan
 * `totalAmount()`. Proyek mengecualikan Closed; supplier/
 * subkontraktor hanya opsi aktif se-scope proyek; repeater
 * `lines` diteruskan lewat mapFormLines. Halaman view
 * menampilkan infolist header + baris dengan aksi issue/cancel
 * yang sama. Form tidak pernah menulis model langsung.
 *
 * Pilihan supplier/material/RabItem/baris MRQ terfilter via
 * closure query terhadap proyek terpilih (baris MRQ hanya yang
 * induknya Submitted se-proyek); service tetap memeriksa ulang
 * semuanya sebelum tulis. Bila proyek belum terpilih, opsi
 * jatuh ke scope lenient aktor (pola opsi attachment
 * transmittal).
 *
 * Tidak ada aksi generik delete. Daftar mengikuti semantik
 * baca lenient entitas baru: aktor platform tanpa filter;
 * aktor terikat hanya company-nya, dan bila terikat cabang
 * hanya baris branch-nya sendiri atau baris level company
 * (branch null). Jalur tulis strict di service/policy.
 */
class PurchaseOrderResource extends Resource
{
    protected static ?string $model = PurchaseOrder::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pengadaan & Gudang';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCurrencyDollar;

    protected static ?int $navigationSort = 3;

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
     * Petakan kode exception domain PurchaseOrderService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            'SUPPLIER_NOT_USABLE' => 'supplier_id',
            'SUBCONTRACTOR_NOT_USABLE' => 'subcontractor_id',
            'CONTRACT_OUT_OF_SCOPE' => 'contract_id',
            'EXCHANGE_RATE_NOT_FOUND' => 'currency_code',
            'PURCHASE_ORDER_NOT_DRAFT', 'PURCHASE_ORDER_NOT_CANCELLABLE' => 'status',
            default => 'lines',
        };

        $messages = [
            'PROJECT_CLOSED' => 'PO tidak dapat dibuat/diubah untuk proyek Closed.',
            'SUPPLIER_NOT_USABLE' => 'Supplier tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'SUBCONTRACTOR_NOT_USABLE' => 'Subkontraktor tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'CONTRACT_OUT_OF_SCOPE' => 'Kontrak harus milik proyek yang sama dan tidak terarsip.',
            'PURCHASE_ORDER_NOT_DRAFT' => 'Baris hanya dapat diubah selama PO berstatus Draft.',
            'PURCHASE_ORDER_NOT_CANCELLABLE' => 'PO tidak dapat dibatalkan pada status/tahap ini.',
            'PURCHASE_ORDER_NO_LINES' => 'PO wajib memiliki minimal satu baris.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'RAB_ITEM_NOT_USABLE' => 'Item RAB tidak dapat dipakai (terarsip atau berasal dari proyek lain).',
            'PURCHASE_ORDER_LINE_MATERIAL_MISMATCH' => 'Baris MRQ rujukan tidak valid atau materialnya berbeda dari baris PO.',
            'PURCHASE_ORDER_LINE_RAB_MISMATCH' => 'Item RAB baris PO berbeda dari baris MRQ rujukan.',
            'PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY' => 'Jumlah pesanan melampaui kuantitas baris MRQ rujukan.',
            'SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME' => 'Jumlah kuantitas subkon melampaui volume item RAB.',
            'PURCHASE_REQUEST_NOT_SUBMITTED' => 'Baris MRQ rujukan sudah tidak Submitted sehingga PO tidak dapat diterbitkan.',
            'MATERIAL_APPROVAL_REQUIRED' => 'Material kritis wajib memiliki submittal Approved sebelum PO diterbitkan.',
            'EXCHANGE_RATE_NOT_FOUND' => 'Kurs mata uang PO ke mata uang proyek tidak ditemukan untuk tanggal pesanan.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data PO tidak valid.'],
        ]);
    }

    /**
     * Judul notifikasi manusiawi untuk kode exception domain
     * PurchaseOrderService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; PO tidak dapat diterbitkan/dibatalkan.',
            'PURCHASE_ORDER_NOT_DRAFT' => 'PO hanya dapat diterbitkan dari status Draft.',
            'PURCHASE_ORDER_NOT_CANCELLABLE' => 'PO tidak dapat dibatalkan pada status/tahap ini.',
            'PURCHASE_ORDER_NO_LINES' => 'PO wajib memiliki minimal satu baris.',
            'SUPPLIER_NOT_USABLE' => 'Supplier tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'SUBCONTRACTOR_NOT_USABLE' => 'Subkontraktor tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME' => 'Jumlah kuantitas subkon melampaui volume item RAB.',
            'CONTRACT_OUT_OF_SCOPE' => 'Kontrak harus milik proyek yang sama dan tidak terarsip.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'PURCHASE_REQUEST_NOT_SUBMITTED' => 'Baris MRQ rujukan sudah tidak Submitted sehingga PO tidak dapat diterbitkan.',
            'MATERIAL_APPROVAL_REQUIRED' => 'Material kritis wajib memiliki submittal Approved sebelum PO diterbitkan.',
            'EXCHANGE_RATE_NOT_FOUND' => 'Kurs mata uang PO ke mata uang proyek tidak ditemukan untuk tanggal pesanan.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service PO.',
        };
    }

    /**
     * Jalankan transisi service (issue/cancel) dan laporkan
     * hasilnya sebagai notifikasi, mengikuti pola aksi transisi
     * resource lain. Dipakai aksi tabel dan halaman view.
     */
    public static function runTransition(callable $transition, string $successMessage): void
    {
        try {
            $transition();
            Notification::make()
                ->title($successMessage)
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data PO tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(static::domainExceptionTitle($e))
                ->danger()
                ->send();
        }
    }

    /**
     * Petakan state repeater form `lines` menjadi daftar baris
     * bentuk service (dipakai halaman create dan edit). Untuk
     * PO subkon kunci material/MRQ pada state form selalu
     * dinullkan (field itu hidden pada type subkon; service
     * tetap menolak kunci terisi dari pemanggil langsung).
     *
     * @return list<array<string, mixed>>
     */
    public static function mapFormLines(mixed $rawLines, bool $isSubcontractor = false): array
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
                'material_id' => $isSubcontractor ? null : ($item['material_id'] ?? null),
                'rab_item_id' => isset($item['rab_item_id']) && $item['rab_item_id'] !== '' ? $item['rab_item_id'] : null,
                'purchase_request_line_id' => $isSubcontractor ? null : (isset($item['purchase_request_line_id']) && $item['purchase_request_line_id'] !== '' ? $item['purchase_request_line_id'] : null),
                'quantity' => $item['quantity'] ?? null,
                'unit_price' => $item['unit_price'] ?? null,
            ];
        }

        return $lines;
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
            // Opsi hanya proyek tidak Closed dalam scope lenient
            // aktor (company aktor wajib; aktor terikat cabang
            // hanya proyek cabangnya sendiri atau level company;
            // platform tanpa filter scope). Service tetap memeriksa
            // ulang scope strict + Closed sebelum tulis.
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

        // Pola dua-jenis: `type` root menentukan blok pihak dan
        // syarat baris repeater (`../../type` dari item repeater).
        $isMaterial = static fn (Get $get): bool => $get('type') !== PurchaseOrder::TYPE_SUBCONTRACTOR;
        $isSubcontractor = static fn (Get $get): bool => $get('type') === PurchaseOrder::TYPE_SUBCONTRACTOR;
        $lineIsMaterial = static fn (Get $get): bool => $get('../../type') !== PurchaseOrder::TYPE_SUBCONTRACTOR;
        $lineIsSubcontractor = static fn (Get $get): bool => $get('../../type') === PurchaseOrder::TYPE_SUBCONTRACTOR;

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $projectScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->disabledOn('edit')
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang PO mengikuti proyek; proyek tidak dapat diubah lewat edit.'),
                Select::make('type')
                    ->label('Tipe PO')
                    ->options([
                        PurchaseOrder::TYPE_MATERIAL => 'Material',
                        PurchaseOrder::TYPE_SUBCONTRACTOR => 'Subkontraktor',
                    ])
                    ->default(PurchaseOrder::TYPE_MATERIAL)
                    ->required()
                    ->live()
                    ->disabledOn('edit')
                    ->helperText('Material memakai supplier dan baris material; subkontraktor memakai subkontraktor dan baris item RAB pekerjaan. Tipe tidak dapat diubah lewat edit.'),
                Select::make('supplier_id')
                    ->label('Supplier')
                    ->options(static function (Get $get): array {
                        return static::supplierOptionsForProject(static::relatedProjectId($get));
                    })
                    ->visible($isMaterial)
                    ->required($isMaterial)
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya supplier aktif yang se-scope dengan proyek terpilih.'),
                Select::make('subcontractor_id')
                    ->label('Subkontraktor')
                    ->options(static function (Get $get): array {
                        return static::subcontractorOptionsForProject(static::relatedProjectId($get));
                    })
                    ->visible($isSubcontractor)
                    ->required($isSubcontractor)
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya subkontraktor aktif yang se-scope dengan proyek terpilih.'),
                Select::make('contract_id')
                    ->label('Kontrak (opsional)')
                    ->options(static function (Get $get): array {
                        return static::contractOptionsForProject(static::relatedProjectId($get));
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya kontrak milik proyek terpilih.'),
                TextInput::make('currency_code')
                    ->label('Mata uang')
                    ->nullable()
                    ->helperText('Kosong = mata uang proyek. Bila terisi wajib mata uang dikenal (default atau tabel currencies).'),
                DatePicker::make('order_date')
                    ->label('Tanggal pesanan')
                    ->required()
                    ->helperText('Format Y-m-d.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable(),
                TextInput::make('total_amount')
                    ->label('Total PO (turunan)')
                    ->disabled()
                    ->dehydrated(false)
                    ->visibleOn('edit')
                    ->helperText('Total bcmath dari seluruh baris; tidak disimpan sebagai kolom.'),
                Repeater::make('lines')
                    ->label('Baris pesanan')
                    ->schema([
                        Select::make('material_id')
                            ->label('Material')
                            ->options(static function (Get $get): array {
                                return static::materialOptionsForProject(static::relatedProjectId($get));
                            })
                            ->visible($lineIsMaterial)
                            ->required($lineIsMaterial)
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya material aktif yang se-scope dengan proyek terpilih.'),
                        Select::make('rab_item_id')
                            ->label('Item RAB')
                            ->options(static function (Get $get): array {
                                return static::rabItemOptionsForProject(static::relatedProjectId($get));
                            })
                            ->required($lineIsSubcontractor)
                            ->searchable()
                            ->preload()
                            ->helperText('Untuk material: opsional, hanya item RAB milik proyek terpilih. Untuk subkontraktor: wajib per baris dan kuantitas kumulatif tidak boleh melampaui volume item RAB.'),
                        Select::make('purchase_request_line_id')
                            ->label('Baris MRQ rujukan (opsional)')
                            ->options(static function (Get $get): array {
                                return static::requestLineOptionsForProject(static::relatedProjectId($get));
                            })
                            ->visible($lineIsMaterial)
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya baris MRQ Submitted milik proyek terpilih; kuantitas kumulatif tidak boleh melampaui baris MRQ.'),
                        TextInput::make('quantity')
                            ->label('Kuantitas pesan')
                            ->numeric()
                            ->required()
                            ->helperText('Harus lebih besar dari nol (skala 4). Satuan mengikuti material atau item RAB.'),
                        TextInput::make('unit_price')
                            ->label('Harga satuan')
                            ->numeric()
                            ->required()
                            ->helperText('Boleh nol (skala 2). Harga nol tidak menimbulkan hutang.'),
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
                    ->label('Nomor PO')
                    ->placeholder('Belum terbit'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        PurchaseOrder::STATUS_ISSUED => 'success',
                        PurchaseOrder::STATUS_COMPLETED => 'warning',
                        PurchaseOrder::STATUS_CANCELLED => 'danger',
                        default => 'primary',
                    }),
                TextEntry::make('type')
                    ->label('Tipe')
                    ->placeholder('-'),
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('supplier.name')
                    ->label('Supplier')
                    ->placeholder('-'),
                TextEntry::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->placeholder('-'),
                TextEntry::make('contract.number')
                    ->label('Kontrak')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextEntry::make('exchange_rate_to_project')
                    ->label('Kurs ke proyek')
                    ->placeholder('-')
                    ->numeric(6),
                TextEntry::make('order_date')
                    ->label('Tanggal pesan')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('issuer.name')
                    ->label('Diterbitkan oleh')
                    ->placeholder('-'),
                TextEntry::make('issued_at')
                    ->label('Diterbitkan pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('lines')
                    ->label('Baris pesanan')
                    ->schema([
                        TextEntry::make('material.code')
                            ->label('Material')
                            ->placeholder('-'),
                        TextEntry::make('rabItem.code')
                            ->label('Item RAB')
                            ->placeholder('Umum'),
                        TextEntry::make('purchaseRequestLine.purchaseRequest.number')
                            ->label('MRQ rujukan')
                            ->placeholder('-'),
                        TextEntry::make('quantity')
                            ->label('Kuantitas')
                            ->numeric(4),
                        TextEntry::make('unit_price')
                            ->label('Harga satuan')
                            ->numeric(2),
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
                    ->label('Nomor PO')
                    ->placeholder('Belum terbit')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('supplier.name')
                    ->label('Supplier')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('contract.number')
                    ->label('Kontrak')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('type')
                    ->badge()
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        PurchaseOrder::STATUS_ISSUED => 'success',
                        PurchaseOrder::STATUS_COMPLETED => 'warning',
                        PurchaseOrder::STATUS_CANCELLED => 'danger',
                        default => 'primary',
                    }),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('order_date')
                    ->label('Tanggal pesan')
                    ->date()
                    ->sortable(),
                TextColumn::make('total_amount')
                    ->label('Total')
                    ->state(static fn (PurchaseOrder $record): string => $record->totalAmount())
                    ->numeric(2),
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
                    ->visible(static function (PurchaseOrder $record): bool {
                        $user = auth()->user();

                        return $record->status === PurchaseOrder::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    }),
                Action::make('issue')
                    ->label('Terbitkan')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (PurchaseOrder $record): bool {
                        $user = auth()->user();

                        return $record->status === PurchaseOrder::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (PurchaseOrder $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): PurchaseOrder => app(PurchaseOrderService::class)
                                ->issue((int) $record->getKey(), $actor),
                            'PO berhasil diterbitkan.',
                        );
                    }),
                Action::make('cancel')
                    ->label('Batalkan')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (PurchaseOrder $record): bool {
                        $user = auth()->user();

                        return in_array($record->status, [
                            PurchaseOrder::STATUS_DRAFT,
                            PurchaseOrder::STATUS_ISSUED,
                        ], true)
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (PurchaseOrder $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): PurchaseOrder => app(PurchaseOrderService::class)
                                ->cancel((int) $record->getKey(), $actor),
                            'PO berhasil dibatalkan.',
                        );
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
            'index' => ListPurchaseOrders::route('/'),
            'create' => CreatePurchaseOrder::route('/create'),
            'view' => ViewPurchaseOrder::route('/{record}'),
            'edit' => EditPurchaseOrder::route('/{record}/edit'),
        ];
    }

    /**
     * Id proyek yang dipilih pada form root dari konteks field
     * di dalam item repeater (`lines.{key}.<field>`); null bila
     * belum terpilih atau jalur relatif tidak ter-resolve —
     * pemanggil jatuh ke scope lenient aktor.
     */
    private static function relatedProjectId(Get $get): ?int
    {
        $projectId = $get('../../project_id');

        if ($projectId === null || $projectId === '') {
            $projectId = $get('project_id');
        }

        return is_numeric($projectId) ? (int) $projectId : null;
    }

    /**
     * Opsi supplier aktif untuk scope proyek terpilih: se-company
     * dengan proyek dan cabang kompatibel strict (bila proyek
     * terikat cabang, supplier wajib cabang yang sama) lewat
     * closure query; tanpa proyek terpilih, scope lenient aktor.
     * Supplier terarsip dikecualikan (whereNull deleted_at karena
     * tanpa global scope). Service tetap memeriksa ulang semuanya.
     *
     * @return array<int, string>
     */
    private static function supplierOptionsForProject(?int $projectId): array
    {
        $query = Supplier::query()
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
            ->mapWithKeys(static fn (Supplier $supplier): array => [
                (int) $supplier->id => trim((string) $supplier->code).' — '.trim((string) $supplier->name),
            ])
            ->all();
    }

    /**
     * Opsi subkontraktor aktif untuk scope proyek terpilih:
     * se-company dengan proyek dan cabang kompatibel strict
     * (bila proyek terikat cabang, subkontraktor wajib cabang
     * yang sama) lewat closure query; tanpa proyek terpilih,
     * scope lenient aktor. Subkontraktor terarsip dikecualikan
     * (whereNull deleted_at karena tanpa global scope — model
     * subkontraktor memakai BranchScope). Spesialisasi
     * subkontraktor hanya data master, tidak digerbang.
     * Service tetap memeriksa ulang semuanya.
     *
     * @return array<int, string>
     */
    private static function subcontractorOptionsForProject(?int $projectId): array
    {
        $query = Subcontractor::query()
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
            ->mapWithKeys(static fn (Subcontractor $subcontractor): array => [
                (int) $subcontractor->id => trim((string) $subcontractor->code).' — '.trim((string) $subcontractor->name),
            ])
            ->all();
    }

    /**
     * Opsi kontrak untuk proyek terpilih; tanpa proyek terpilih,
     * scope lenient aktor (se-company). Kontrak terarsip
     * dikecualikan. Service tetap memeriksa ulang semuanya.
     *
     * @return array<int, string>
     */
    private static function contractOptionsForProject(?int $projectId): array
    {
        $query = Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->orderBy('number')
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
            ->mapWithKeys(static fn (Contract $contract): array => [
                (int) $contract->id => trim((string) $contract->number),
            ])
            ->all();
    }

    /**
     * Opsi material aktif untuk scope proyek terpilih (pola MRQ):
     * se-company dengan proyek dan cabang kompatibel strict;
     * tanpa proyek terpilih, scope lenient aktor. Material
     * terarsip dikecualikan. Service tetap memeriksa ulang.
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

    /**
     * Opsi baris MRQ Submitted untuk proyek terpilih lewat
     * whereHas induk; tanpa proyek terpilih hanya induk
     * Submitted se-company aktor (lenient). Baris MRQ terarsip
     * dikecualikan. Service tetap memeriksa ulang semuanya
     * termasuk guard kumulatif.
     *
     * @return array<int, string>
     */
    private static function requestLineOptionsForProject(?int $projectId): array
    {
        $query = PurchaseRequestLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->with(['purchaseRequest', 'material'])
            ->whereHas('purchaseRequest', static function (Builder $query) use ($projectId): void {
                $query->where('status', PurchaseRequest::STATUS_SUBMITTED);

                if ($projectId !== null) {
                    $query->where('project_id', $projectId);

                    return;
                }

                $actor = auth()->user();

                if ($actor instanceof User && $actor->company_id !== null) {
                    $query->where('company_id', (int) $actor->company_id);
                }
            })
            ->orderBy('id');

        return $query->get()
            ->mapWithKeys(static function (PurchaseRequestLine $line): array {
                $number = trim((string) ($line->purchaseRequest?->number ?? 'MRQ'));
                $material = $line->material;
                $materialLabel = $material !== null
                    ? trim((string) $material->code).' — '.trim((string) $material->name)
                    : 'Material';

                return [
                    (int) $line->id => $number.' / '.$materialLabel.' ('.trim((string) $line->quantity).')',
                ];
            })
            ->all();
    }
}
