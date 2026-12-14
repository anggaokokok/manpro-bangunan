<?php

namespace App\Domains\Contract\Filament\Resources;

use App\Domains\Contract\Filament\Resources\Pages\CreateTender;
use App\Domains\Contract\Filament\Resources\Pages\ListTenders;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderBid;
use App\Domains\Contract\Services\TenderService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Support\CompanyScopedUniqueRule;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource tender: digerbang permission contract.tenders.* lewat
 * TenderPolicy; pembuatan berjalan lewat TenderService::create
 * sebagai satu-satunya pembuat (termasuk peserta awal dari repeater
 * `participants`, yang diteruskan sebagai data service — bukan
 * repeater relasi yang menulis model langsung). Transisi status
 * hanya lewat aksi award/cancel yang memanggil service yang sama.
 * Interfaces task ini tidak mendefinisikan update tender, jadi tidak
 * ada halaman edit tender pada tahap ini.
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch null).
 */
class TenderResource extends Resource
{
    protected static ?string $model = Tender::class;

    protected static string|UnitEnum|null $navigationGroup = 'Proyek & Kontrak';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'title';

    /**
     * @return array<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['title', 'code'];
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
     * Paksa scope mengikuti aktor terikat (pola ProjectResource).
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

    /**
     * Petakan kode exception domain service menjadi error field form
     * (pola ContractResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'TENDER_CLIENT_OUT_OF_SCOPE' => 'client_id',
            'TENDER_NOT_OPEN', 'TENDER_ALREADY_AWARDED' => 'status',
            'TENDER_CROSS_COMPANY_BID' => 'winning_bid_id',
            'PROJECT_MANAGER_OUT_OF_SCOPE' => 'project_manager_id',
            'CONTRACT_CURRENCY_MISMATCH' => 'currency_code',
            default => 'client_id',
        };

        $messages = [
            'TENDER_CLIENT_OUT_OF_SCOPE' => 'Klien tender harus berada di company yang sama.',
            'PROJECT_CLIENT_OUT_OF_SCOPE' => 'Klien proyek harus berada di company yang sama.',
            'PROJECT_MANAGER_OUT_OF_SCOPE' => 'Project manager harus se-company dan kompatibel cabang dengan proyek.',
            'CONTRACT_CURRENCY_MISMATCH' => 'Mata uang kontrak harus sama dengan mata uang bid pemenang.',
            'TENDER_NOT_OPEN' => 'Tender ini tidak lagi Open.',
            'TENDER_ALREADY_AWARDED' => 'Tender ini sudah di-award.',
            'TENDER_CROSS_COMPANY_BID' => 'Bid pemenang harus berasal dari tender dan company yang sama.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data tender tidak valid.'],
        ]);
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

        $clientScopeLookup = static function (Builder $query): Builder {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);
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
                    ->unique(table: 'tenders', column: 'code', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope()),
                TextInput::make('title')
                    ->label('Judul tender')
                    ->required()
                    ->maxLength(255),
                Select::make('client_id')
                    ->label('Klien')
                    ->relationship('client', 'name', $clientScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                TextInput::make('estimated_value')
                    ->label('Nilai estimasi')
                    ->numeric()
                    ->nullable()
                    ->minValue(0),
                TextInput::make('currency_code')
                    ->label('Kode mata uang')
                    ->default(static fn (): string => app(CurrencyService::class)->defaultCurrency())
                    ->required()
                    ->maxLength(255),
                DatePicker::make('submission_deadline')
                    ->label('Batas pengumpulan')
                    ->nullable(),
                Repeater::make('participants')
                    ->label('Peserta awal')
                    ->visibleOn('create')
                    ->schema([
                        TextInput::make('participant_name')
                            ->label('Nama peserta')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('contact_name')
                            ->label('Nama kontak')
                            ->nullable()
                            ->maxLength(255),
                        TextInput::make('contact_phone')
                            ->label('Telepon kontak')
                            ->nullable()
                            ->maxLength(255),
                        TextInput::make('contact_email')
                            ->label('Email kontak')
                            ->email()
                            ->nullable()
                            ->maxLength(255),
                        Textarea::make('notes')
                            ->label('Catatan')
                            ->nullable()
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->defaultItems(0)
                    ->helperText('Peserta awal diteruskan ke TenderService saat tender dibuat; peserta susulan lewat TenderService::addParticipant.'),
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
                TextColumn::make('title')
                    ->label('Judul')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('client.name')
                    ->label('Klien')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Tender::STATUS_AWARDED => 'success',
                        Tender::STATUS_CANCELLED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('estimated_value')
                    ->label('Estimasi')
                    ->numeric(2)
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('submission_deadline')
                    ->label('Batas pengumpulan')
                    ->date()
                    ->placeholder('-')
                    ->sortable()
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
                Action::make('award')
                    ->label('Award Pemenang')
                    ->color('success')
                    ->form([
                        Select::make('winning_bid_id')
                            ->label('Bid pemenang')
                            ->options(static function ($record): array {
                                if (! $record instanceof Tender) {
                                    return [];
                                }

                                return TenderBid::query()
                                    ->where('tender_id', (int) $record->id)
                                    ->with('participant')
                                    ->get()
                                    ->mapWithKeys(static fn (TenderBid $bid): array => [
                                        (int) $bid->id => trim(
                                            ($bid->participant?->participant_name ?? 'Peserta')
                                            .' — '.$bid->amount.' '.$bid->currency_code
                                        ),
                                    ])
                                    ->all();
                            })
                            ->required()
                            ->searchable(),
                        Select::make('project_manager_id')
                            ->label('Project Manager')
                            ->options(static function ($record): array {
                                if (! $record instanceof Tender) {
                                    return [];
                                }

                                return User::query()
                                    ->where('company_id', (int) $record->company_id)
                                    ->get()
                                    ->filter(static fn (User $user): bool => $record->branch_id === null
                                        || $user->branch_id === null
                                        || (int) $user->branch_id === (int) $record->branch_id)
                                    ->mapWithKeys(static fn (User $user): array => [(int) $user->id => $user->name])
                                    ->all();
                            })
                            ->required()
                            ->searchable(),
                        DatePicker::make('start_date')
                            ->label('Tanggal mulai proyek')
                            ->required(),
                        DatePicker::make('end_date')
                            ->label('Tanggal selesai proyek')
                            ->required()
                            ->afterOrEqual('start_date'),
                        TextInput::make('retention_percent')
                            ->label('Persen retensi')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(100),
                        TextInput::make('code')
                            ->label('Kode proyek')
                            ->nullable()
                            ->maxLength(255)
                            ->helperText('Kosong = mengikuti kode tender.'),
                        TextInput::make('name')
                            ->label('Nama proyek')
                            ->nullable()
                            ->maxLength(255)
                            ->helperText('Kosong = mengikuti judul tender.'),
                        TextInput::make('contract_value')
                            ->label('Nilai kontrak')
                            ->numeric()
                            ->nullable()
                            ->minValue(0)
                            ->helperText('Kosong = nilai bid pemenang.'),
                        TextInput::make('currency_code')
                            ->label('Kode mata uang proyek/kontrak')
                            ->nullable()
                            ->maxLength(255)
                            ->helperText('Kosong = mata uang bid pemenang.'),
                        TextInput::make('estimated_value')
                            ->label('Nilai estimasi proyek awal')
                            ->numeric()
                            ->nullable()
                            ->minValue(0)
                            ->helperText('Kosong = nilai bid pemenang.'),
                        TextInput::make('payment_term_days')
                            ->label('Hari syarat termin pembayaran')
                            ->numeric()
                            ->nullable()
                            ->minValue(0),
                        Textarea::make('payment_term_description')
                            ->label('Deskripsi syarat termin')
                            ->nullable()
                            ->columnSpanFull(),
                        Repeater::make('retention_release_schedule')
                            ->label('Jadwal pelepasan retensi')
                            ->schema([
                                TextInput::make('stage')
                                    ->label('Stage')
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('percent')
                                    ->label('Persen')
                                    ->numeric()
                                    ->required()
                                    ->minValue(0),
                                TagsInput::make('conditions')
                                    ->label('Kondisi')
                                    ->placeholder('Tambah kondisi, tekan Enter'),
                            ])
                            ->columns(2)
                            ->columnSpanFull()
                            ->defaultItems(0),
                    ])
                    ->visible(static function (Tender $record): bool {
                        $user = auth()->user();

                        return $record->status === Tender::STATUS_OPEN
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Tender $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        $winningBidId = (int) ($data['winning_bid_id'] ?? 0);
                        unset($data['winning_bid_id']);

                        static::runTransition(
                            static fn (): Contract => app(TenderService::class)
                                ->award((int) $record->getKey(), $winningBidId, $data, $actor),
                            'Tender berhasil di-award; proyek dan kontrak aktif tercipta.',
                        );
                    }),
                Action::make('cancel')
                    ->label('Batalkan')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (Tender $record): bool {
                        $user = auth()->user();

                        return $record->status === Tender::STATUS_OPEN
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Tender $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Tender => app(TenderService::class)
                                ->cancel((int) $record->getKey(), $actor),
                            'Tender berhasil dibatalkan.',
                        );
                    }),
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
            'index' => ListTenders::route('/'),
            'create' => CreateTender::route('/create'),
        ];
    }

    /**
     * Jalankan transisi service dan laporkan hasilnya sebagai
     * notifikasi (pola ProjectResource).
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
                ->title('Data tender tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            $mapped = self::mapDomainExceptionToValidation($e);
            $message = collect($mapped->errors())->flatten()->first() ?? $e->getMessage();

            Notification::make()
                ->title((string) $message)
                ->danger()
                ->send();
        }
    }
}
