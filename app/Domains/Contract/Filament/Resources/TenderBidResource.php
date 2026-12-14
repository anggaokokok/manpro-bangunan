<?php

namespace App\Domains\Contract\Filament\Resources;

use App\Domains\Contract\Filament\Resources\Pages\CreateTenderBid;
use App\Domains\Contract\Filament\Resources\Pages\ListTenderBids;
use App\Domains\Contract\Models\TenderBid;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Services\CurrencyService;
use BackedEnum;
use DomainException;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource bid tender: pembuatan lewat TenderService::submitBid
 * (CreateTenderBid), bukan tulis model langsung. Bid adalah
 * submission — tidak ada halaman edit/update pada tahap ini dan
 * `is_winner` tidak dapat diisi dari form; penandaan pemenang hanya
 * lewat TenderService::award.
 *
 * Daftar mengikuti semantik baca lenient terhadap denormalisasi
 * bid sendiri (pola ProjectResource): aktor platform tanpa filter,
 * aktor terikat hanya company-nya (branch sendiri atau null).
 */
class TenderBidResource extends Resource
{
    protected static ?string $model = TenderBid::class;

    protected static string|UnitEnum|null $navigationGroup = 'Proyek & Kontrak';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static ?int $navigationSort = 5;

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
     * (pola ContractResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = 'participant_id';

        $messages = [
            'TENDER_NOT_OPEN' => 'Tender peserta ini tidak lagi Open; bid tidak dapat disubmit.',
            'TENDER_ALREADY_AWARDED' => 'Tender peserta ini sudah di-award.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data bid tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $participantScopeLookup = static function (Builder $query): Builder {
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
                Select::make('participant_id')
                    ->label('Peserta tender')
                    ->relationship('participant', 'participant_name', $participantScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Bid hanya dapat disubmit pada tender yang masih Open.'),
                TextInput::make('amount')
                    ->label('Nilai bid')
                    ->numeric()
                    ->required()
                    ->minValue(0),
                TextInput::make('currency_code')
                    ->label('Kode mata uang')
                    ->default(static fn (): string => app(CurrencyService::class)->defaultCurrency())
                    ->required()
                    ->maxLength(255),
                DatePicker::make('submitted_at')
                    ->label('Tanggal pengumpulan bid')
                    ->required(),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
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
                    ->placeholder('Semua cabang')
                    ->searchable(),
                TextColumn::make('tender.code')
                    ->label('Tender')
                    ->searchable(),
                TextColumn::make('participant.participant_name')
                    ->label('Peserta')
                    ->searchable(),
                TextColumn::make('amount')
                    ->label('Nilai bid')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('submitted_at')
                    ->label('Tanggal submit')
                    ->date()
                    ->sortable(),
                IconColumn::make('is_winner')
                    ->label('Pemenang')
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
            'index' => ListTenderBids::route('/'),
            'create' => CreateTenderBid::route('/create'),
        ];
    }
}
