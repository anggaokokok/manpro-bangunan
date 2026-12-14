<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Engineering\Filament\Resources\Pages\CreateRabItem;
use App\Domains\Engineering\Filament\Resources\Pages\EditRabItem;
use App\Domains\Engineering\Filament\Resources\Pages\ListRabItems;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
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
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource item RAB: CRUD digerbang permission
 * engineering.rab-items.* lewat RabItemPolicy (scope mengikuti
 * revisi induk); pembuatan/pengubahan/penghapusan berjalan lewat
 * RabRevisionService sebagai satu-satunya pengubah item.
 *
 * Create bercabang di page handler: work_item_id terisi dan
 * unit_price kosong berarti addItemFromWorkItem (harga AHSP
 * template, final-normalized); selain itu addItem manual. Edit
 * berjalan lewat updateItem. Tidak ada DeleteAction — penghapusan
 * lewat aksi tabel remove yang memanggil removeItem, sehingga
 * bobot item tersisa selalu dihitung ulang service.
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch null).
 */
class RabItemResource extends Resource
{
    protected static ?string $model = RabItem::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquaresPlus;

    protected static ?int $navigationSort = 2;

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
     * Petakan kode exception domain service menjadi error field form
     * agar kegagalan bisnis tampil sebagai validation error, bukan
     * HTTP 500 (pola resource lain untuk DomainException).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'RAB_REVISION_NOT_DRAFT', 'RAB_REVISION_NOT_APPROVED' => 'status',
            'RAB_ITEM_UNIT_OUT_OF_SCOPE' => 'unit_id',
            'RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE' => 'work_item_id',
            'RAB_ITEM_CURRENCY_MISMATCH' => 'currency_code',
            default => 'code',
        };

        $messages = [
            'RAB_REVISION_NOT_DRAFT' => 'Hanya revisi Draft yang itemnya dapat diubah.',
            'RAB_REVISION_NOT_APPROVED' => 'Hanya revisi Approved yang dapat disalin.',
            'RAB_ITEM_UNIT_OUT_OF_SCOPE' => 'Unit tidak tersedia untuk revisi ini (lintas-scope, terarsip, atau nonaktif).',
            'RAB_ITEM_WORK_ITEM_OUT_OF_SCOPE' => 'Template AHSP tidak tersedia untuk revisi ini (lintas-scope, terarsip, atau nonaktif).',
            'RAB_ITEM_CURRENCY_MISMATCH' => 'Mata uang item harus sama dengan mata uang proyek.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data item RAB tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $revisionScopeLookup = static function (Builder $query): Builder {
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
        };

        $companyScopeLookup = static function (Builder $query): Builder {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);
            }

            return $query;
        };

        return $schema
            ->components([
                Select::make('rab_revision_id')
                    ->label('Revisi RAB')
                    ->relationship('rabRevision', 'title', $revisionScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->disabledOn('edit'),
                Select::make('work_item_id')
                    ->label('Template AHSP')
                    ->relationship('workItem', 'name', $companyScopeLookup)
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Kosong untuk item manual. Dengan harga satuan kosong, item disalin dari template ini.'),
                TextInput::make('code')
                    ->label('Kode item')
                    ->required()
                    ->maxLength(255),
                TextInput::make('name')
                    ->label('Nama item')
                    ->nullable()
                    ->maxLength(255)
                    ->helperText('Kosong pada jalur template mengikuti nama template.'),
                Textarea::make('specification')
                    ->label('Spesifikasi')
                    ->nullable()
                    ->columnSpanFull(),
                Select::make('unit_id')
                    ->label('Satuan')
                    ->relationship('unit', 'symbol', $companyScopeLookup)
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Kosong pada jalur template mengikuti satuan template.'),
                TextInput::make('volume')
                    ->label('Volume')
                    ->numeric()
                    ->required()
                    ->minValue(0),
                TextInput::make('unit_price')
                    ->label('Harga satuan')
                    ->numeric()
                    ->nullable()
                    ->minValue(0)
                    ->helperText('Kosong dengan template terpilih = harga satuan AHSP template.'),
                TextInput::make('currency_code')
                    ->label('Kode mata uang')
                    ->nullable()
                    ->maxLength(255)
                    ->helperText('Kosong = mengikuti mata uang proyek.'),
                Toggle::make('requires_shop_drawing')
                    ->label('Wajib shop drawing')
                    ->default(false),
                Toggle::make('requires_lab_test')
                    ->label('Wajib lab test')
                    ->default(false),
                Toggle::make('requires_qc_inspection')
                    ->label('Wajib QC inspection')
                    ->default(false),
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
                TextColumn::make('rabRevision.title')
                    ->label('Revisi RAB')
                    ->searchable(),
                TextColumn::make('code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('workItem.name')
                    ->label('Template AHSP')
                    ->placeholder('Manual')
                    ->searchable(),
                TextColumn::make('unit.symbol')
                    ->label('Satuan')
                    ->searchable(),
                TextColumn::make('volume')
                    ->numeric(4)
                    ->sortable(),
                TextColumn::make('unit_price')
                    ->label('Harga satuan')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('Nominal')
                    ->state(static fn (RabItem $record): string => $record->computedAmount())
                    ->numeric(2),
                TextColumn::make('weight_percent')
                    ->label('Bobot (%)')
                    ->numeric(4)
                    ->sortable(),
                TextColumn::make('currency_code')
                    ->label('Mata uang')
                    ->toggleable(),
                IconColumn::make('requires_shop_drawing')
                    ->label('Shop drawing')
                    ->boolean()
                    ->toggleable(),
                IconColumn::make('requires_lab_test')
                    ->label('Lab test')
                    ->boolean()
                    ->toggleable(),
                IconColumn::make('requires_qc_inspection')
                    ->label('QC')
                    ->boolean()
                    ->toggleable(),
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
                EditAction::make()
                    ->visible(static function (RabItem $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('update', $record);
                    }),
                Action::make('remove')
                    ->label('Hapus dari revisi')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (RabItem $record): bool {
                        $user = auth()->user();
                        $revision = $record->rabRevision;

                        return $revision !== null
                            && $revision->status === RabRevision::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (RabItem $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runRemove(
                            static function () use ($record, $actor): void {
                                app(RabRevisionService::class)->removeItem((int) $record->getKey(), $actor);
                            },
                        );
                    }),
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
            'index' => ListRabItems::route('/'),
            'create' => CreateRabItem::route('/create'),
            'edit' => EditRabItem::route('/{record}/edit'),
        ];
    }

    /**
     * Jalankan penghapusan service dan laporkan hasilnya sebagai
     * notifikasi, mengikuti pola aksi transisi resource lain.
     */
    private static function runRemove(callable $remove): void
    {
        try {
            $remove();
            Notification::make()
                ->title('Item berhasil dihapus dari revisi; bobot item tersisa dihitung ulang.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data item RAB tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();
        }
    }
}
