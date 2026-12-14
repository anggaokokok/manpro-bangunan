<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\CreatePurchaseRequest;
use App\Domains\Procurement\Filament\Resources\Pages\EditPurchaseRequest;
use App\Domains\Procurement\Filament\Resources\Pages\ListPurchaseRequests;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Services\PurchaseRequestService;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
 * Resource MRQ: kebutuhan material proyek sebagai dokumen
 * bernomor dengan lifecycle Draft -> Submitted -> Cancelled.
 *
 * Pembuatan berjalan lewat CreatePurchaseRequest yang memanggil
 * PurchaseRequestService::create (proyek ter-scope tanpa Closed,
 * repeater `lines` diteruskan apa adanya); halaman edit hanya
 * untuk Draft dan memanggil updateDraft (mengganti seluruh
 * baris; proyek header tidak berubah). Aksi tabel `submit`
 * (Draft + can update) dan `cancel` (Draft/Submitted + can
 * update) memanggil service yang sama. Form tidak pernah menulis
 * model langsung.
 *
 * Pilihan material pada repeater terfilter aktif untuk scope
 * proyek terpilih (se-company; cabang kompatibel strict terhadap
 * branch proyek) lewat closure query, dan pilihan RabItem
 * terfilter proyek terpilih; service tetap memeriksa ulang
 * semuanya sebelum nomor dialokasikan. Bila proyek belum
 * terpilih, opsi jatuh ke scope lenient aktor (pola opsi
 * attachment transmittal).
 *
 * Tidak ada aksi generik delete: arsip dokumen memakai cancel
 * (pola amendment). Daftar mengikuti semantik baca lenient
 * entitas baru: aktor platform tanpa filter; aktor terikat hanya
 * company-nya, dan bila terikat cabang hanya baris branch-nya
 * sendiri atau baris level company (branch null). Jalur tulis
 * strict di service/policy.
 */
class PurchaseRequestResource extends Resource
{
    protected static ?string $model = PurchaseRequest::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pengadaan & Gudang';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 1;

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
     * Petakan kode exception domain PurchaseRequestService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            'PURCHASE_REQUEST_NOT_DRAFT', 'PURCHASE_REQUEST_INVALID_TRANSITION' => 'status',
            default => 'lines',
        };

        $messages = [
            'PROJECT_CLOSED' => 'MRQ tidak dapat dibuat/diubah untuk proyek Closed.',
            'PURCHASE_REQUEST_NO_LINES' => 'MRQ wajib memiliki minimal satu baris material.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'RAB_ITEM_NOT_USABLE' => 'Item RAB tidak dapat dipakai (terarsip atau berasal dari proyek lain).',
            'PURCHASE_REQUEST_NOT_DRAFT' => 'Baris hanya dapat diubah selama MRQ berstatus Draft.',
            'PURCHASE_REQUEST_INVALID_TRANSITION' => 'Transisi status MRQ tidak valid.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data MRQ tidak valid.'],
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

            $requiredDate = $item['required_date'] ?? null;

            if ($requiredDate instanceof DateTimeInterface) {
                $requiredDate = $requiredDate->format('Y-m-d');
            }

            $lines[] = [
                'material_id' => $item['material_id'] ?? null,
                'rab_item_id' => isset($item['rab_item_id']) && $item['rab_item_id'] !== '' ? $item['rab_item_id'] : null,
                'quantity' => $item['quantity'] ?? null,
                'required_date' => $requiredDate === '' ? null : $requiredDate,
                'notes' => $item['notes'] ?? null,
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
            // ulang scope strict + Closed sebelum nomor dialokasikan.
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
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang MRQ mengikuti proyek; proyek tidak dapat diubah lewat edit.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable(),
                Repeater::make('lines')
                    ->label('Baris kebutuhan material')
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
                        TextInput::make('quantity')
                            ->label('Kuantitas kebutuhan')
                            ->numeric()
                            ->required()
                            ->helperText('Harus lebih besar dari nol (skala 4). Satuan mengikuti material.'),
                        DatePicker::make('required_date')
                            ->label('Tanggal kebutuhan')
                            ->nullable()
                            ->helperText('Format Y-m-d. Kosong = mengikuti tanggal pembuatan untuk penomoran.'),
                        TextInput::make('notes')
                            ->label('Catatan baris')
                            ->nullable()
                            ->maxLength(255),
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
                    ->label('Nomor MRQ')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('requester.name')
                    ->label('Pemohon')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        PurchaseRequest::STATUS_SUBMITTED => 'success',
                        PurchaseRequest::STATUS_CANCELLED => 'danger',
                        default => 'primary',
                    }),
                TextColumn::make('submitted_at')
                    ->label('Diajukan pada')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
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
                    ->visible(static function (PurchaseRequest $record): bool {
                        $user = auth()->user();

                        return $record->status === PurchaseRequest::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    }),
                Action::make('submit')
                    ->label('Ajukan')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(static function (PurchaseRequest $record): bool {
                        $user = auth()->user();

                        return $record->status === PurchaseRequest::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (PurchaseRequest $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): PurchaseRequest => app(PurchaseRequestService::class)
                                ->submit((int) $record->getKey(), $actor),
                            'MRQ berhasil diajukan.',
                        );
                    }),
                Action::make('cancel')
                    ->label('Batalkan')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (PurchaseRequest $record): bool {
                        $user = auth()->user();

                        return ($record->status === PurchaseRequest::STATUS_DRAFT
                                || $record->status === PurchaseRequest::STATUS_SUBMITTED)
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (PurchaseRequest $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): PurchaseRequest => app(PurchaseRequestService::class)
                                ->cancel((int) $record->getKey(), $actor),
                            'MRQ berhasil dibatalkan.',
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
            'index' => ListPurchaseRequests::route('/'),
            'create' => CreatePurchaseRequest::route('/create'),
            'edit' => EditPurchaseRequest::route('/{record}/edit'),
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
     * Opsi material aktif untuk scope proyek terpilih: se-company
     * dengan proyek dan cabang kompatibel strict (bila proyek
     * terikat cabang, material wajib cabang yang sama) lewat
     * closure query; tanpa proyek terpilih, scope lenient aktor.
     * Material terarsip dikecualikan (whereNull deleted_at karena
     * tanpa global scope). Service tetap memeriksa ulang semuanya.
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
     * Jalankan transisi service dan laporkan hasilnya sebagai
     * notifikasi, mengikuti pola aksi transisi resource lain.
     */
    private static function runTransition(callable $transition, string $successMessage): void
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
                ->title('Data MRQ tidak valid.')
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
     * Judul notifikasi manusiawi untuk kode exception domain
     * PurchaseRequestService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; MRQ tidak dapat diubah.',
            'PURCHASE_REQUEST_NOT_DRAFT' => 'Baris hanya dapat diubah selama MRQ berstatus Draft.',
            'PURCHASE_REQUEST_INVALID_TRANSITION' => 'Transisi status MRQ tidak valid.',
            'PURCHASE_REQUEST_NO_LINES' => 'MRQ wajib memiliki minimal satu baris material.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai untuk proyek ini.',
            'RAB_ITEM_NOT_USABLE' => 'Item RAB tidak dapat dipakai untuk proyek ini.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service MRQ.',
        };
    }
}
