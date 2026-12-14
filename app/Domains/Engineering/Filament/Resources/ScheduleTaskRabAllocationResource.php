<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleTaskRabAllocation;
use App\Domains\Engineering\Filament\Resources\Pages\EditScheduleTaskRabAllocation;
use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleTaskRabAllocations;
use App\Domains\Engineering\Models\ScheduleTaskRabAllocation;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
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
 * Resource alokasi bobot task ke item RAB: pembuatan/
 * pengubahan/penghapusan digerbang permission
 * engineering.schedule-allocations.* lewat
 * ScheduleTaskRabAllocationPolicy dan berjalan lewat
 * ScheduleCurveService sebagai satu-satunya pembuat alokasi.
 *
 * Select task dan item dibatasi query closure ke scope
 * perusahaan aktor (branch-null lenient, pola daftar);
 * validasi kesamaan revisi/proyek, status Planned task,
 * plafon bobot item, dan scope strict proyek tetap wewenang
 * service, bukan form. Edit hanya mengubah bobot: pasangan
 * task/item tampil disabled.
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya
 * baris branch-nya sendiri atau baris level company.
 */
class ScheduleTaskRabAllocationResource extends Resource
{
    protected static ?string $model = ScheduleTaskRabAllocation::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartPie;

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
     * Petakan kode exception domain service menjadi error field
     * form agar kegagalan bisnis tampil sebagai validation
     * error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT' => 'allocated_weight_percent',
            'SCHEDULE_ALLOCATION_CROSS_REVISION',
            'SCHEDULE_ALLOCATION_CROSS_PROJECT',
            'SCHEDULE_ALLOCATION_TASK_CANCELLED' => 'schedule_task_id',
            default => 'allocated_weight_percent',
        };

        $messages = [
            'SCHEDULE_ALLOCATION_CROSS_REVISION' => 'Task dan item RAB harus berada pada revisi RAB yang sama.',
            'SCHEDULE_ALLOCATION_CROSS_PROJECT' => 'Task dan item RAB harus berada dalam proyek yang sama.',
            'SCHEDULE_ALLOCATION_TASK_CANCELLED' => 'Task berstatus Cancelled tidak dapat menerima alokasi bobot.',
            'SCHEDULE_ALLOCATION_EXCEEDS_ITEM_WEIGHT' => 'Total bobot alokasi item tidak boleh melebihi bobot item.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data alokasi jadwal tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $actorScopeLookup = static function (Builder $query): Builder {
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
                Select::make('schedule_task_id')
                    ->label('Task jadwal')
                    ->relationship('scheduleTask', 'code', $actorScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->disabledOn('edit')
                    ->helperText('Hanya task Planned yang dapat menerima alokasi baru.'),
                Select::make('rab_item_id')
                    ->label('Item RAB')
                    ->relationship('rabItem', 'code', $actorScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->disabledOn('edit')
                    ->helperText('Task dan item harus berada pada revisi RAB yang sama.'),
                TextInput::make('allocated_weight_percent')
                    ->label('Bobot teralokasi (%)')
                    ->numeric()
                    ->required()
                    ->helperText('Porsi bobot item (persen dari total revisi) untuk task ini; total alokasi item tidak boleh melebihi bobot item.'),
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
                TextColumn::make('scheduleTask.code')
                    ->label('Task')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('rabItem.code')
                    ->label('Item RAB')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('allocated_weight_percent')
                    ->label('Bobot teralokasi (%)')
                    ->numeric(4)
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
                EditAction::make()
                    ->visible(static function (ScheduleTaskRabAllocation $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('update', $record);
                    }),
                Action::make('remove')
                    ->label('Hapus alokasi')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (ScheduleTaskRabAllocation $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('delete', $record);
                    })
                    ->action(static function (ScheduleTaskRabAllocation $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('delete', $record)) {
                            abort(403);
                        }

                        static::runRemove(
                            static function () use ($record, $actor): void {
                                app(ScheduleCurveService::class)->removeAllocation((int) $record->getKey(), $actor);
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
                ->title('Alokasi berhasil dihapus.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data alokasi jadwal tidak valid.')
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
            'index' => ListScheduleTaskRabAllocations::route('/'),
            'create' => CreateScheduleTaskRabAllocation::route('/create'),
            'edit' => EditScheduleTaskRabAllocation::route('/{record}/edit'),
        ];
    }
}
