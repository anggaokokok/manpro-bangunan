<?php

namespace App\Domains\Contract\Filament\Resources;

use App\Domains\Contract\Filament\Resources\Pages\CreateTenderClarification;
use App\Domains\Contract\Filament\Resources\Pages\EditTenderClarification;
use App\Domains\Contract\Filament\Resources\Pages\ListTenderClarifications;
use App\Domains\Contract\Models\TenderClarification;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource klarifikasi tender: pembuatan lewat
 * TenderService::addClarification dan penjawaban lewat
 * TenderService::answerClarification (halaman edit adalah halaman
 * jawaban — pertanyaan/tender disabled pada edit), bukan tulis
 * model langsung. Status Answered ditetapkan service ketika
 * jawaban terisi.
 *
 * Daftar mengikuti semantik baca lenient terhadap denormalisasi
 * klarifikasi sendiri (pola ProjectResource).
 */
class TenderClarificationResource extends Resource
{
    protected static ?string $model = TenderClarification::class;

    protected static string|UnitEnum|null $navigationGroup = 'Proyek & Kontrak';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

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
     * Petakan kode exception domain service menjadi error field form
     * (pola ContractResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = 'tender_id';

        $messages = [
            'TENDER_NOT_OPEN' => 'Tender ini tidak lagi Open; klarifikasi tidak dapat diubah.',
            'TENDER_ALREADY_AWARDED' => 'Tender ini sudah di-award.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data klarifikasi tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $tenderScopeLookup = static function (Builder $query): Builder {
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
                Select::make('tender_id')
                    ->label('Tender')
                    ->relationship('tender', 'title', $tenderScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->disabledOn('edit')
                    ->helperText('Klarifikasi hanya dapat dibuat/dijawab pada tender yang masih Open.'),
                Textarea::make('question')
                    ->label('Pertanyaan')
                    ->required()
                    ->disabledOn('edit')
                    ->columnSpanFull(),
                Textarea::make('answer')
                    ->label('Jawaban')
                    ->nullable()
                    ->visibleOn('edit')
                    ->columnSpanFull(),
                DatePicker::make('clarified_at')
                    ->label('Tanggal klarifikasi')
                    ->nullable()
                    ->visibleOn('create'),
                Select::make('status')
                    ->label('Status')
                    ->options([
                        TenderClarification::STATUS_OPEN => TenderClarification::STATUS_OPEN,
                        TenderClarification::STATUS_ANSWERED => TenderClarification::STATUS_ANSWERED,
                    ])
                    ->visibleOn('edit')
                    ->disabled(),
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
                TextColumn::make('question')
                    ->label('Pertanyaan')
                    ->limit(60)
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        TenderClarification::STATUS_ANSWERED => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('clarified_at')
                    ->label('Tanggal klarifikasi')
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
                EditAction::make()->label('Jawab'),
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
            'index' => ListTenderClarifications::route('/'),
            'create' => CreateTenderClarification::route('/create'),
            'edit' => EditTenderClarification::route('/{record}/edit'),
        ];
    }
}
