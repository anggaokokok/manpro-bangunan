<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleTaskDependency;
use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleTaskDependencies;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Engineering\Services\ScheduleService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
 * Resource dependensi task: pembuatan digerbang permission
 * engineering.schedule-dependencies.* lewat
 * ScheduleTaskDependencyPolicy dan berjalan lewat
 * ScheduleService::addDependency; penghapusan dari tabel
 * berjalan lewat removeDependency. Tidak ada halaman edit:
 * service belum memiliki method pengubah dependensi.
 *
 * Select predecessor/successor dibatasi query closure ke task
 * se-company aktor (branch-null lenient, pola daftar);
 * validasi satu-proyek/se-revisi tetap ditegakkan service.
 * Siklus jaringan bukan urusan resource ini — penolakan
 * siklus adalah tanggung jawab CpmService (Task 8).
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya
 * baris branch-nya sendiri atau baris level company.
 */
class ScheduleTaskDependencyResource extends Resource
{
    protected static ?string $model = ScheduleTaskDependency::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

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
     * Petakan kode exception domain service menjadi error field
     * form agar kegagalan bisnis tampil sebagai validation
     * error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'SCHEDULE_DEPENDENCY_SELF' => 'successor_task_id',
            'SCHEDULE_DEPENDENCY_CROSS_PROJECT', 'SCHEDULE_DEPENDENCY_CROSS_REVISION' => 'predecessor_task_id',
            default => 'predecessor_task_id',
        };

        $messages = [
            'SCHEDULE_DEPENDENCY_SELF' => 'Task tidak dapat bergantung pada dirinya sendiri.',
            'SCHEDULE_DEPENDENCY_CROSS_PROJECT' => 'Predecessor dan successor harus berada dalam proyek yang sama.',
            'SCHEDULE_DEPENDENCY_CROSS_REVISION' => 'Predecessor dan successor yang sama-sama terikat revisi RAB harus pada revisi yang sama.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data dependensi jadwal tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $taskScopeLookup = static function (Builder $query): Builder {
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
                Select::make('successor_task_id')
                    ->label('Task successor')
                    ->relationship('successorTask', 'code', $taskScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                Select::make('predecessor_task_id')
                    ->label('Task predecessor')
                    ->relationship('predecessorTask', 'code', $taskScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Kedua task harus berada dalam proyek yang sama.'),
                Select::make('type')
                    ->label('Tipe dependensi')
                    ->options([
                        ScheduleTaskDependency::TYPE_FS => ScheduleTaskDependency::TYPE_FS,
                        ScheduleTaskDependency::TYPE_SS => ScheduleTaskDependency::TYPE_SS,
                        ScheduleTaskDependency::TYPE_FF => ScheduleTaskDependency::TYPE_FF,
                        ScheduleTaskDependency::TYPE_SF => ScheduleTaskDependency::TYPE_SF,
                    ])
                    ->default(ScheduleTaskDependency::TYPE_FS)
                    ->required(),
                TextInput::make('lag_days')
                    ->label('Lag (hari)')
                    ->numeric()
                    ->default(0)
                    ->minValue(-999)
                    ->maxValue(999)
                    ->required()
                    ->helperText('Boleh negatif, antara -999 dan 999 hari.'),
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
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('predecessorTask.code')
                    ->label('Predecessor')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('successorTask.code')
                    ->label('Successor')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->badge()
                    ->sortable(),
                TextColumn::make('lag_days')
                    ->label('Lag (hari)')
                    ->numeric()
                    ->sortable(),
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
                Action::make('remove')
                    ->label('Hapus dependensi')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (ScheduleTaskDependency $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('delete', $record);
                    })
                    ->action(static function (ScheduleTaskDependency $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('delete', $record)) {
                            abort(403);
                        }

                        static::runRemove(
                            static function () use ($record, $actor): void {
                                app(ScheduleService::class)->removeDependency((int) $record->getKey(), $actor);
                            },
                        );
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * Jalankan penghapusan service dan laporkan hasilnya
     * sebagai notifikasi (pola RabItemResource::runRemove).
     */
    private static function runRemove(callable $remove): void
    {
        try {
            $remove();
            Notification::make()
                ->title('Dependensi berhasil dihapus.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data dependensi jadwal tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListScheduleTaskDependencies::route('/'),
            'create' => CreateScheduleTaskDependency::route('/create'),
        ];
    }
}
