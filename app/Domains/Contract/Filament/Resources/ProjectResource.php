<?php

namespace App\Domains\Contract\Filament\Resources;

use App\Domains\Contract\Filament\Resources\Pages\CreateProject;
use App\Domains\Contract\Filament\Resources\Pages\EditProject;
use App\Domains\Contract\Filament\Resources\Pages\ListProjects;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Services\ProjectService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Support\CompanyScopedUniqueRule;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Resource proyek: CRUD digerbang permission contract.projects.*
 * lewat ProjectPolicy; pembuatan/pengubahan berjalan lewat
 * ProjectService sebagai satu-satunya pembuat/pengubah (pola
 * CreateDocumentAttachment/CreateMaterial), dan transisi status
 * hanya lewat aksi activate/close yang memanggil service yang sama.
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola DocumentAttachmentResource): aktor platform tanpa filter
 * company/branch; aktor terikat hanya company-nya, dan bila terikat
 * cabang hanya baris branch-nya sendiri atau baris level company
 * (branch null). Model Project tidak memakai BranchScope strict.
 * Aksi hapus Filament memicu soft-delete (arsip); unique kode
 * per company tetap permanen termasuk baris terarsip.
 */
class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;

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
     * Paksa scope mengikuti aktor terikat, apa pun isi form yang
     * disubmit (field terikat disabled tidak ikut dehidrasi): company
     * selalu company aktor, branch selalu branch aktor bila aktor
     * terikat cabang. Mencegah baris berpindah company/cabang lewat
     * create/edit (pola resource master).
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

        $projectManagerScopeLookup = static function (Builder $query): Builder {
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
                $companySelect,
                $branchSelect,
                TextInput::make('code')
                    ->required()
                    ->maxLength(255)
                    ->unique(table: 'projects', column: 'code', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope()),
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Select::make('client_id')
                    ->label('Klien')
                    ->relationship('client', 'name', $clientScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                Select::make('project_manager_id')
                    ->label('Project Manager')
                    ->relationship('projectManager', 'name', $projectManagerScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                TextInput::make('estimated_value')
                    ->label('Nilai estimasi awal')
                    ->numeric()
                    ->nullable(),
                TextInput::make('currency_code')
                    ->label('Kode mata uang')
                    ->default(static fn (): string => app(CurrencyService::class)->defaultCurrency())
                    ->required()
                    ->maxLength(255),
                DatePicker::make('start_date')
                    ->label('Tanggal mulai')
                    ->nullable(),
                DatePicker::make('end_date')
                    ->label('Tanggal selesai')
                    ->nullable()
                    ->afterOrEqual('start_date'),
                Select::make('status')
                    ->label('Status')
                    ->options([
                        Project::STATUS_DRAFT => Project::STATUS_DRAFT,
                        Project::STATUS_ACTIVE => Project::STATUS_ACTIVE,
                        Project::STATUS_CLOSED => Project::STATUS_CLOSED,
                    ])
                    ->default(Project::STATUS_DRAFT)
                    ->visibleOn('create')
                    ->required()
                    ->helperText('Transisi status sesudah pembuatan lewat aksi Aktifkan/Tutup pada daftar.'),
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
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('client.name')
                    ->label('Klien')
                    ->searchable(),
                TextColumn::make('projectManager.name')
                    ->label('Project Manager')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Project::STATUS_ACTIVE => 'success',
                        Project::STATUS_CLOSED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('estimated_value')
                    ->label('Estimasi awal')
                    ->numeric(2)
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
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $record->status === Project::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Project $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Project => app(ProjectService::class)
                                ->activate((int) $record->getKey(), $actor),
                            'Proyek berhasil diaktifkan.',
                        );
                    }),
                Action::make('close')
                    ->label('Tutup')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return ($record->status === Project::STATUS_DRAFT
                            || $record->status === Project::STATUS_ACTIVE)
                            && $user instanceof User
                            && $user->can('close', $record);
                    })
                    ->action(static function (Project $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('close', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Project => app(ProjectService::class)
                                ->close((int) $record->getKey(), $actor),
                            'Proyek berhasil ditutup.',
                        );
                    }),
                EditAction::make()
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('update', $record);
                    }),
                DeleteAction::make()
                    ->visible(static function (Project $record): bool {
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
            'index' => ListProjects::route('/'),
            'create' => CreateProject::route('/create'),
            'edit' => EditProject::route('/{record}/edit'),
        ];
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
                ->title('Data proyek tidak valid.')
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
