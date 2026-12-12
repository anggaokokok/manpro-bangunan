<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\CreatePurchaseOrder;
use App\Domains\Procurement\Filament\Resources\Pages\EditPurchaseOrder;
use App\Domains\Procurement\Filament\Resources\Pages\ListPurchaseOrders;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use DomainException;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Resource PO material: pesanan Draft tanpa nomor (penerbitan
 * dan nomor adalah Task 4; resource ini sengaja tidak memuat
 * aksi issue/cancel).
 *
 * Pembuatan berjalan lewat CreatePurchaseOrder yang memanggil
 * PurchaseOrderService::createDraft (proyek mengecualikan
 * Closed; supplier hanya opsi aktif se-scope proyek; repeater
 * `lines` diteruskan apa adanya); halaman edit hanya untuk
 * Draft dan memanggil updateDraftLines (header terpilih +
 * seluruh baris), menampilkan total turunan `totalAmount()`.
 * Form tidak pernah menulis model langsung.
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
            'CONTRACT_OUT_OF_SCOPE' => 'contract_id',
            'PURCHASE_ORDER_NOT_DRAFT' => 'status',
            default => 'lines',
        };

        $messages = [
            'PROJECT_CLOSED' => 'PO tidak dapat dibuat/diubah untuk proyek Closed.',
            'SUPPLIER_NOT_USABLE' => 'Supplier tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'CONTRACT_OUT_OF_SCOPE' => 'Kontrak harus milik proyek yang sama dan tidak terarsip.',
            'PURCHASE_ORDER_NOT_DRAFT' => 'Baris hanya dapat diubah selama PO berstatus Draft.',
            'PURCHASE_ORDER_NO_LINES' => 'PO wajib memiliki minimal satu baris material.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'RAB_ITEM_NOT_USABLE' => 'Item RAB tidak dapat dipakai (terarsip atau berasal dari proyek lain).',
            'PURCHASE_ORDER_LINE_MATERIAL_MISMATCH' => 'Baris MRQ rujukan tidak valid atau materialnya berbeda dari baris PO.',
            'PURCHASE_ORDER_LINE_RAB_MISMATCH' => 'Item RAB baris PO berbeda dari baris MRQ rujukan.',
            'PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY' => 'Jumlah pesanan melampaui kuantitas baris MRQ rujukan.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data PO tidak valid.'],
        ]);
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
                'material_id' => $item['material_id'] ?? null,
                'rab_item_id' => isset($item['rab_item_id']) && $item['rab_item_id'] !== '' ? $item['rab_item_id'] : null,
                'purchase_request_line_id' => isset($item['purchase_request_line_id']) && $item['purchase_request_line_id'] !== '' ? $item['purchase_request_line_id'] : null,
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
                Select::make('supplier_id')
                    ->label('Supplier')
                    ->options(static function (Get $get): array {
                        return static::supplierOptionsForProject(static::relatedProjectId($get));
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya supplier aktif yang se-scope dengan proyek terpilih.'),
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
                    ->label('Baris pesanan material')
                    ->schema([
                        Select::make('material_id')
                            ->label('Material')
                            ->options(static function (Get $get): array {
                                return static::materialOptionsForProject(static::relatedProjectId($get));
                            })
                            ->required()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya material aktif yang se-scope dengan proyek terpilih.'),
                        Select::make('rab_item_id')
                            ->label('Item RAB (opsional)')
                            ->options(static function (Get $get): array {
                                return static::rabItemOptionsForProject(static::relatedProjectId($get));
                            })
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya item RAB milik proyek terpilih.'),
                        Select::make('purchase_request_line_id')
                            ->label('Baris MRQ rujukan (opsional)')
                            ->options(static function (Get $get): array {
                                return static::requestLineOptionsForProject(static::relatedProjectId($get));
                            })
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya baris MRQ Submitted milik proyek terpilih; kuantitas kumulatif tidak boleh melampaui baris MRQ.'),
                        TextInput::make('quantity')
                            ->label('Kuantitas pesan')
                            ->numeric()
                            ->required()
                            ->helperText('Harus lebih besar dari nol (skala 4). Satuan mengikuti material.'),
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
                EditAction::make()
                    ->visible(static function (PurchaseOrder $record): bool {
                        $user = auth()->user();

                        return $record->status === PurchaseOrder::STATUS_DRAFT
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
            'index' => ListPurchaseOrders::route('/'),
            'create' => CreatePurchaseOrder::route('/create'),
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
