<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleTask;
use App\Domains\Engineering\Filament\Resources\Pages\EditScheduleTask;
use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleTasks;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
 * Resource task jadwal: CRUD digerbang permission
 * engineering.schedule-tasks.* lewat ScheduleTaskPolicy;
 * pembuatan/pengubahan berjalan lewat ScheduleService sebagai
 * satu-satunya penghitung duration_days dan penegak validasi
 * tanggal/revisi. Milestone dan dependensi adalah resource
 * terpisah; tidak ada aksi CPM apa pun di resource ini.
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya
 * baris branch-nya sendiri atau baris level company.
 */
class ScheduleTaskResource extends Resource
{
    protected static ?string $model = ScheduleTask::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 3;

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
     * Petakan kode exception domain service menjadi error field
     * form agar kegagalan bisnis tampil sebagai validation
     * error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'SCHEDULE_TASK_REVISION_CROSS_PROJECT' => 'rab_revision_id',
            default => 'code',
        };

        $messages = [
            'SCHEDULE_TASK_REVISION_CROSS_PROJECT' => 'Revisi RAB harus milik proyek yang dipilih.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data task jadwal tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $scopeLookup = static function (Builder $query): Builder {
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
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $scopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->disabledOn('edit'),
                Select::make('rab_revision_id')
                    ->label('Revisi RAB')
                    ->relationship('rabRevision', 'title', $scopeLookup)
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional. Bila diisi wajib revisi milik proyek yang dipilih.'),
                TextInput::make('code')
                    ->label('Kode task')
                    ->required()
                    ->maxLength(255),
                TextInput::make('name')
                    ->label('Nama task')
                    ->required()
                    ->maxLength(255),
                Textarea::make('description')
                    ->label('Deskripsi')
                    ->nullable()
                    ->columnSpanFull(),
                DatePicker::make('planned_start_date')
                    ->label('Tanggal mulai rencana')
                    ->required(),
                DatePicker::make('planned_end_date')
                    ->label('Tanggal selesai rencana')
                    ->required()
                    ->afterOrEqual('planned_start_date'),
                Select::make('status')
                    ->label('Status')
                    ->options([
                        ScheduleTask::STATUS_PLANNED => ScheduleTask::STATUS_PLANNED,
                        ScheduleTask::STATUS_CANCELLED => ScheduleTask::STATUS_CANCELLED,
                    ])
                    ->default(ScheduleTask::STATUS_PLANNED)
                    ->required(),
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
                TextColumn::make('rabRevision.title')
                    ->label('Revisi RAB')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('planned_start_date')
                    ->label('Mulai rencana')
                    ->date()
                    ->sortable(),
                TextColumn::make('planned_end_date')
                    ->label('Selesai rencana')
                    ->date()
                    ->sortable(),
                TextColumn::make('duration_days')
                    ->label('Durasi (hari inklusif)')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        ScheduleTask::STATUS_CANCELLED => 'danger',
                        default => 'success',
                    }),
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
                    ->visible(static function (ScheduleTask $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('update', $record);
                    }),
                DeleteAction::make()
                    ->visible(static function (ScheduleTask $record): bool {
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
            'index' => ListScheduleTasks::route('/'),
            'create' => CreateScheduleTask::route('/create'),
            'edit' => EditScheduleTask::route('/{record}/edit'),
        ];
    }
}
