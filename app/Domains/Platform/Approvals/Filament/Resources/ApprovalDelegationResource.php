<?php

namespace App\Domains\Platform\Approvals\Filament\Resources;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\CreateApprovalDelegation;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\EditApprovalDelegation;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\ListApprovalDelegations;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Resource delegasi dasar: pembuatan berjalan lewat
 * CreateApprovalDelegation::handleRecordCreation yang memanggil
 * ApprovalDelegationService::grant (validasi jendela waktu dan
 * delegator != delegate di satu tempat); pencabutan lewat toggle
 * is_active pada edit. Digerbang approvals.config.manage + scope.
 */
class ApprovalDelegationResource extends Resource
{
    protected static ?string $model = ApprovalDelegation::class;

    protected static string|UnitEnum|null $navigationGroup = 'Platform & Sistem';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?int $navigationSort = 7;

    /**
     * Daftar mengikuti ApprovalDelegationPolicy (fix round 1/5):
     * delegasi adalah objek level-company dan tabelnya tidak
     * memiliki kolom branch_id. Aktor platform melihat semua;
     * aktor level-company (branch_id null) hanya company-nya;
     * aktor branch-bound selalu mendapat daftar kosong — tanpa
     * menyaring kolom branch_id yang tidak ada (di PostgreSQL
     * query seperti itu akan QueryException).
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $actor = auth()->user();

        if ($actor instanceof User && $actor->company_id !== null) {
            if ($actor->branch_id !== null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('company_id', (int) $actor->company_id);
            }
        }

        return $query;
    }

    /**
     * Paksa company mengikuti aktor terikat, apa pun isi form (field
     * terikat disabled tidak ikut dehidrasi) — pola Task 5/6.
     * Delegasi memang tidak memiliki branch_id: delegasi bersifat
     * per company.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forceScopeForBoundActor(array $data, User $actor): array
    {
        if ($actor->company_id !== null) {
            $data['company_id'] = (int) $actor->company_id;
        }

        return $data;
    }

    public static function form(Schema $schema): Schema
    {
        $actor = auth()->user();
        $isBoundActor = $actor instanceof User && $actor->company_id !== null;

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

        $userScope = static function (Builder $query): Builder {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);
            }

            return $query;
        };

        return $schema
            ->components([
                $companySelect,
                Select::make('delegator_id')
                    ->label('Delegator (pemberi kewenangan)')
                    ->relationship('delegator', 'name', $userScope)
                    ->required()
                    ->searchable()
                    ->preload(),
                Select::make('delegate_id')
                    ->label('Delegate (penerima kewenangan)')
                    ->relationship('delegate', 'name', $userScope)
                    ->required()
                    ->searchable()
                    ->preload(),
                DateTimePicker::make('valid_from')
                    ->label('Berlaku dari')
                    ->required(),
                DateTimePicker::make('valid_to')
                    ->label('Berlaku sampai')
                    ->required(),
                Toggle::make('is_active')
                    ->label('Aktif')
                    ->default(true)
                    ->helperText('Nonaktifkan untuk mencabut delegasi.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('Company')
                    ->sortable(),
                TextColumn::make('delegator.name')
                    ->label('Delegator')
                    ->searchable(),
                TextColumn::make('delegate.name')
                    ->label('Delegate')
                    ->searchable(),
                TextColumn::make('valid_from')
                    ->label('Berlaku dari')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('valid_to')
                    ->label('Berlaku sampai')
                    ->dateTime()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                EditAction::make(),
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
            'index' => ListApprovalDelegations::route('/'),
            'create' => CreateApprovalDelegation::route('/create'),
            'edit' => EditApprovalDelegation::route('/{record}/edit'),
        ];
    }
}
