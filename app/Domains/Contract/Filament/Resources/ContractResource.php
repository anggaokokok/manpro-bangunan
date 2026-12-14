<?php

namespace App\Domains\Contract\Filament\Resources;

use App\Domains\Contract\Filament\Resources\Pages\CreateContract;
use App\Domains\Contract\Filament\Resources\Pages\EditContract;
use App\Domains\Contract\Filament\Resources\Pages\ListContracts;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Services\ContractService;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource kontrak: CRUD digerbang permission contract.contracts.*
 * lewat ContractPolicy; pembuatan/pengubahan berjalan lewat
 * ContractService sebagai satu-satunya pembuat/pengubah, dan
 * transisi status hanya lewat aksi activate/complete/terminate
 * yang memanggil service yang sama. Kontrak tidak memiliki approval
 * chain sendiri.
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch null). Model
 * Contract tidak memakai BranchScope strict.
 *
 * `number`/`status` tidak dapat diisi dari form create (nomor dari
 * numbering service, status awal Draft); repeater jaminan awal
 * diteruskan sebagai `guarantees` pada data yang sama ke service —
 * repeater tidak menulis model guarantee langsung.
 *
 * Aksi tabel `releaseRetention` (Task 7) mencatat kas keluar
 * pelepasan retensi lewat
 * `FinancialTransactionService::releaseRetention` dengan
 * project_id/contract_id diturunkan dari record kontrak;
 * aksi hanya tampil bila aktor memegang permission buat
 * transaksi kas, dan service memeriksa ulang scope strict,
 * proyek tidak Closed, kesesuaian kontrak, stage jadwal,
 * periode, dan plafon tertahan sebelum tulis.
 */
class ContractResource extends Resource
{
    protected static ?string $model = Contract::class;

    protected static string|UnitEnum|null $navigationGroup = 'Proyek & Kontrak';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static ?int $navigationSort = 2;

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
     * Petakan kode exception domain service menjadi error field form
     * agar kegagalan bisnis tampil sebagai validation error, bukan
     * HTTP 500 (pola resource lain untuk DomainException).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_ALREADY_HAS_CONTRACT' => 'project_id',
            'CONTRACT_CURRENCY_MISMATCH' => 'currency_code',
            'RETENTION_SCHEDULE_EXCEEDS_RETENTION' => 'retention_release_schedule',
            'CONTRACT_CLOSED', 'CONTRACT_STATUS_INVALID_TRANSITION' => 'status',
            default => 'value',
        };

        $messages = [
            'PROJECT_ALREADY_HAS_CONTRACT' => 'Proyek ini sudah memiliki kontrak utama.',
            'CONTRACT_CURRENCY_MISMATCH' => 'Mata uang kontrak harus sama dengan mata uang proyek.',
            'RETENTION_SCHEDULE_EXCEEDS_RETENTION' => 'Total persen jadwal pelepasan retensi melebihi persen retensi.',
            'CONTRACT_CLOSED' => 'Kontrak yang sudah selesai/dihentikan tidak dapat diubah.',
            'CONTRACT_STATUS_INVALID_TRANSITION' => 'Transisi status kontrak tidak valid.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data kontrak tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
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

        return $schema
            ->components([
                TextInput::make('number')
                    ->label('Nomor kontrak')
                    ->visibleOn('edit')
                    ->disabled(),
                Select::make('status')
                    ->label('Status')
                    ->options([
                        Contract::STATUS_DRAFT => Contract::STATUS_DRAFT,
                        Contract::STATUS_ACTIVE => Contract::STATUS_ACTIVE,
                        Contract::STATUS_COMPLETED => Contract::STATUS_COMPLETED,
                        Contract::STATUS_TERMINATED => Contract::STATUS_TERMINATED,
                    ])
                    ->visibleOn('edit')
                    ->disabled(),
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $projectScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->disabledOn('edit')
                    ->helperText('Satu proyek memiliki satu kontrak utama. Company/cabang kontrak mengikuti proyek.'),
                TextInput::make('value')
                    ->label('Nilai kontrak asal')
                    ->numeric()
                    ->required()
                    ->minValue(0),
                TextInput::make('currency_code')
                    ->label('Kode mata uang')
                    ->maxLength(255)
                    ->helperText('Kosong = mengikuti mata uang proyek.'),
                DatePicker::make('start_date')
                    ->label('Tanggal mulai')
                    ->nullable(),
                DatePicker::make('end_date')
                    ->label('Tanggal selesai')
                    ->nullable()
                    ->afterOrEqual('start_date'),
                TextInput::make('retention_percent')
                    ->label('Persen retensi')
                    ->numeric()
                    ->default('0.00')
                    ->required()
                    ->minValue(0)
                    ->maxValue(100),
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
                    ->defaultItems(0)
                    ->helperText('Total persen jadwal tidak boleh melebihi persen retensi.'),
                TextInput::make('payment_term_days')
                    ->label('Hari syarat termin pembayaran')
                    ->numeric()
                    ->nullable()
                    ->minValue(0),
                Textarea::make('payment_term_description')
                    ->label('Deskripsi syarat termin')
                    ->nullable()
                    ->columnSpanFull(),
                Repeater::make('guarantees')
                    ->label('Jaminan awal')
                    ->visibleOn('create')
                    ->schema([
                        Select::make('type')
                            ->label('Jenis jaminan')
                            ->options(collect(ContractGuarantee::TYPES)->mapWithKeys(
                                static fn (string $type): array => [$type => $type],
                            )->all())
                            ->default(ContractGuarantee::TYPE_PERFORMANCE)
                            ->required(),
                        TextInput::make('amount')
                            ->label('Nilai jaminan')
                            ->numeric()
                            ->required()
                            ->minValue(0),
                        TextInput::make('currency_code')
                            ->label('Kode mata uang')
                            ->maxLength(255)
                            ->helperText('Kosong = mengikuti mata uang kontrak.'),
                        TextInput::make('issuer')
                            ->label('Penerbit')
                            ->required()
                            ->maxLength(255),
                        DatePicker::make('issued_date')
                            ->label('Tanggal terbit')
                            ->nullable(),
                        DatePicker::make('expires_on')
                            ->label('Tanggal kedaluwarsa')
                            ->required(),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->defaultItems(0),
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
                TextColumn::make('number')
                    ->label('Nomor')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('project.name')
                    ->label('Nama proyek')
                    ->searchable(),
                TextColumn::make('value')
                    ->label('Nilai asal')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Contract::STATUS_ACTIVE => 'success',
                        Contract::STATUS_COMPLETED => 'primary',
                        Contract::STATUS_TERMINATED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('retention_percent')
                    ->label('Retensi (%)')
                    ->numeric(2)
                    ->toggleable(),
                TextColumn::make('payment_term_days')
                    ->label('Termin (hari)')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('start_date')
                    ->date()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('end_date')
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
                Action::make('activate')
                    ->label('Aktifkan')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (Contract $record): bool {
                        $user = auth()->user();

                        return $record->status === Contract::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Contract $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Contract => app(ContractService::class)
                                ->activate((int) $record->getKey(), $actor),
                            'Kontrak berhasil diaktifkan.',
                        );
                    }),
                Action::make('complete')
                    ->label('Selesaikan')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->visible(static function (Contract $record): bool {
                        $user = auth()->user();

                        return $record->status === Contract::STATUS_ACTIVE
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Contract $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Contract => app(ContractService::class)
                                ->complete((int) $record->getKey(), $actor),
                            'Kontrak berhasil diselesaikan.',
                        );
                    }),
                Action::make('terminate')
                    ->label('Hentikan')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (Contract $record): bool {
                        $user = auth()->user();

                        return $record->status === Contract::STATUS_ACTIVE
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Contract $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Contract => app(ContractService::class)
                                ->terminate((int) $record->getKey(), $actor),
                            'Kontrak berhasil dihentikan.',
                        );
                    }),
                Action::make('releaseRetention')
                    ->label('Lepas retensi')
                    ->color('success')
                    ->form(static fn (Contract $record): array => static::releaseRetentionFormComponents($record))
                    ->visible(static function (Contract $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && $user->can('finance.financial-transactions.create');
                    })
                    ->action(static function (Contract $record, array $data): void {
                        ContractResource::runReleaseRetention($record, $data);
                    }),
                EditAction::make()
                    ->visible(static function (Contract $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('update', $record);
                    }),
                DeleteAction::make()
                    ->visible(static function (Contract $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('delete', $record);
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
            'index' => ListContracts::route('/'),
            'create' => CreateContract::route('/create'),
            'edit' => EditContract::route('/{record}/edit'),
        ];
    }

    /**
     * Komponen form aksi lepas retensi: tanggal, nominal,
     * mata uang opsional (kosong = mata uang proyek), stage
     * (select dari `retention_release_schedule` kontrak bila
     * jadwal terisi, selain itu teks bebas opsional),
     * referensi, catatan.
     *
     * @return list<DatePicker|Select|TextInput|Textarea>
     */
    public static function releaseRetentionFormComponents(Contract $record): array
    {
        $schedule = $record->retention_release_schedule;
        $stages = [];

        if (is_array($schedule)) {
            foreach ($schedule as $item) {
                if (is_array($item)) {
                    $stage = trim((string) ($item['stage'] ?? ''));

                    if ($stage !== '') {
                        $stages[$stage] = $stage;
                    }
                }
            }
        }

        $stageField = $stages !== []
            ? Select::make('retention_stage')
                ->label('Tahap pelepasan')
                ->options($stages)
                ->nullable()
                ->searchable()
            : TextInput::make('retention_stage')
                ->label('Tahap pelepasan')
                ->nullable()
                ->maxLength(255)
                ->helperText('Teks bebas; kontrak tidak memiliki jadwal pelepasan retensi.');

        return [
            DatePicker::make('transaction_date')
                ->label('Tanggal pelepasan')
                ->required()
                ->helperText('Format Y-m-d.'),
            TextInput::make('amount')
                ->label('Nominal pelepasan')
                ->required()
                ->helperText('Angka desimal > 0 maksimal 2 digit desimal, dalam mata uang pelepasan.'),
            TextInput::make('currency_code')
                ->label('Mata uang pelepasan')
                ->nullable()
                ->maxLength(255)
                ->helperText('Kosong mengikuti mata uang proyek.'),
            $stageField,
            TextInput::make('reference')
                ->label('Referensi transfer')
                ->nullable()
                ->maxLength(255),
            Textarea::make('notes')
                ->label('Catatan')
                ->nullable()
                ->columnSpanFull(),
        ];
    }

    /**
     * Jalankan aksi lepas retensi tabel dan laporkan hasilnya
     * sebagai notifikasi (pola PayrollEntryResource::runPay).
     * Project/contract diturunkan dari record kontrak, bukan
     * dari form.
     *
     * @param  array<string, mixed>  $data
     */
    public static function runReleaseRetention(Contract $record, array $data): void
    {
        $actor = auth()->user();

        // Gerbang aksi: permission buat transaksi kas; service
        // memeriksa ulang scope/Closed/kontrak/stage/periode/
        // plafon sebelum tulis kas.
        if (! $actor instanceof User || ! $actor->can('finance.financial-transactions.create')) {
            abort(403);
        }

        try {
            app(FinancialTransactionService::class)->releaseRetention([
                'project_id' => (int) $record->project_id,
                'contract_id' => (int) $record->getKey(),
                'transaction_date' => static::normalizeFormDate($data['transaction_date'] ?? null),
                'amount' => $data['amount'] ?? null,
                'currency_code' => $data['currency_code'] ?? null,
                'retention_stage' => $data['retention_stage'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);

            Notification::make()
                ->title('Pelepasan retensi berhasil dicatat.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data pelepasan retensi tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(static::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Kontrak tidak ditemukan.')
                ->danger()
                ->send();
        }
    }

    /**
     * Judul notifikasi aksi lepas retensi untuk kode exception
     * domain service kas (pola PayrollEntryResource).
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; retensi tidak dapat dilepas.',
            'RETENTION_CONTRACT_MISMATCH' => 'Kontrak tidak milik proyek ini.',
            'RETENTION_RELEASE_STAGE_UNKNOWN' => 'Tahap pelepasan tidak ada pada jadwal kontrak.',
            'RETENTION_RELEASE_EXCEEDS_HELD' => 'Nominal pelepasan melampaui sisa retensi tertahan.',
            'EXCHANGE_RATE_NOT_FOUND' => 'Kurs mata uang pelepasan terhadap mata uang proyek tidak ditemukan.',
            'PERIOD_CLOSED' => 'Periode tanggal pelepasan sudah Closed.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal pelepasan belum terdefinisi.',
            default => 'Data pelepasan retensi tidak valid.',
        };
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat
     * menyajikan string Y-m-d maupun instance DateTime)
     * menjadi string Y-m-d untuk service; kosong menjadi null.
     */
    public static function normalizeFormDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === null || $value === '') {
            return null;
        }

        return trim((string) $value);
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
                ->title('Data kontrak tidak valid.')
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
