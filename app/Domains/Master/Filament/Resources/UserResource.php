<?php

namespace App\Domains\Master\Filament\Resources;

use App\Domains\Master\Filament\Resources\Pages\CreateUser;
use App\Domains\Master\Filament\Resources\Pages\EditUser;
use App\Domains\Master\Filament\Resources\Pages\ListUsers;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Role;
use App\Domains\Master\Models\User;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|UnitEnum|null $navigationGroup = 'Platform & Sistem';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUser;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * Validasi target company/branch/role terhadap scope aktor.
     * Aktor platform (company_id null) boleh menargetkan semua company,
     * branch mana pun yang konsisten, dan peran Direksi. Aktor terikat
     * hanya boleh menargetkan company-nya sendiri, branch dalam company
     * itu (branch null diizinkan di level ini), dan tidak boleh
     * menetapkan peran Direksi.
     *
     * @param  array<string, mixed>  $data
     */
    public static function assertTargetWithinActorScope(array $data, User $actor): void
    {
        $companyId = filled($data['company_id'] ?? null) ? (int) $data['company_id'] : null;
        $branchId = filled($data['branch_id'] ?? null) ? (int) $data['branch_id'] : null;
        $roleIds = $data['roles'] ?? [];

        $errors = [];

        // Key memakai state path form Filament (data.*) agar error menempel pada field.
        if ($actor->company_id !== null) {
            if ($companyId === null || $companyId !== (int) $actor->company_id) {
                $errors['data.company_id'] = 'User terikat hanya dapat menargetkan user dalam company sendiri.';
            }

            if ($branchId !== null && $actor->branch_id !== null && $branchId !== (int) $actor->branch_id) {
                $errors['data.branch_id'] = 'User terikat cabang hanya dapat menargetkan cabang sendiri.';
            }

            $roleNames = Role::query()->whereIn('id', (array) $roleIds)->pluck('name');
            if ($roleNames->contains('Direksi')) {
                $errors['data.roles'] = 'Peran Direksi hanya dapat ditetapkan oleh aktor platform.';
            }
        }

        if ($branchId !== null) {
            $branch = Branch::query()->find($branchId);
            if ($branch === null || $companyId === null || (int) $branch->company_id !== $companyId) {
                $errors['data.branch_id'] = 'Branch harus berada dalam company terpilih.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                TextInput::make('password')
                    ->password()
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->maxLength(255),
                Select::make('company_id')
                    ->relationship('company', 'name', function (Builder $query): Builder {
                        $actor = auth()->user();

                        if ($actor instanceof User && $actor->company_id !== null) {
                            $query->whereKey((int) $actor->company_id);
                        }

                        return $query;
                    })
                    ->searchable()
                    ->preload(),
                Select::make('branch_id')
                    ->relationship('branch', 'name', function (Builder $query): Builder {
                        $actor = auth()->user();

                        if ($actor instanceof User && $actor->company_id !== null) {
                            $query->where('company_id', (int) $actor->company_id);

                            if ($actor->branch_id !== null) {
                                $query->whereKey((int) $actor->branch_id);
                            }
                        }

                        return $query;
                    })
                    ->searchable()
                    ->preload(),
                Select::make('roles')
                    ->relationship('roles', 'name', function (Builder $query): Builder {
                        $actor = auth()->user();

                        if ($actor instanceof User && $actor->company_id !== null) {
                            $query->where('name', '!=', 'Direksi');
                        }

                        return $query;
                    })
                    ->multiple()
                    ->preload(),
                Toggle::make('is_active')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('email')
                    ->searchable(),
                TextColumn::make('company.name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('branch.name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('roles.name')
                    ->badge()
                    ->searchable(),
                IconColumn::make('is_active')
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
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
