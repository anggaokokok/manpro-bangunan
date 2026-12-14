<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Filament\Resources\Pages\CreateScheduleMilestone;
use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleMilestones;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Master\Models\User;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource milestone jadwal: pembuatan digerbang permission
 * engineering.schedule-milestones.* lewat
 * ScheduleMilestonePolicy dan berjalan lewat
 * ScheduleService::createMilestone sebagai satu-satunya
 * pembuat milestone. Tidak ada halaman edit: service belum
 * memiliki method pengubah milestone, dan milestone tanpa
 * aksi CPM apa pun (penanda tanggal, bukan node CPM).
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya
 * baris branch-nya sendiri atau baris level company.
 */
class ScheduleMilestoneResource extends Resource
{
    protected static ?string $model = ScheduleMilestone::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?int $navigationSort = 4;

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
            'SCHEDULE_MILESTONE_TASK_CROSS_PROJECT' => 'schedule_task_id',
            default => 'code',
        };

        $messages = [
            'SCHEDULE_MILESTONE_TASK_CROSS_PROJECT' => 'Task harus milik proyek yang dipilih.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data milestone jadwal tidak valid.'],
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

        // Pengecualian proyek Closed hanya untuk lookup select proyek
        // (bukan lookup task yang memakai $scopeLookup bersama):
        // proyek Closed read-only dan service pembuatan milestone
        // menolaknya, jadi jangan tawarkan sebagai opsi.
        $projectLookup = static function (Builder $query) use ($scopeLookup): Builder {
            return $scopeLookup($query)->where('status', '!=', Project::STATUS_CLOSED);
        };

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $projectLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                Select::make('schedule_task_id')
                    ->label('Task (penanda pada task)')
                    ->relationship('scheduleTask', 'code', $scopeLookup)
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional. Bila diisi wajib task milik proyek yang dipilih.'),
                TextInput::make('code')
                    ->label('Kode milestone')
                    ->required()
                    ->maxLength(255),
                TextInput::make('name')
                    ->label('Nama milestone')
                    ->required()
                    ->maxLength(255),
                DatePicker::make('planned_date')
                    ->label('Tanggal rencana')
                    ->required(),
                Textarea::make('description')
                    ->label('Deskripsi')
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
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('scheduleTask.code')
                    ->label('Task')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('planned_date')
                    ->label('Tanggal rencana')
                    ->date()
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
                DeleteAction::make()
                    ->visible(static function (ScheduleMilestone $record): bool {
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
            'index' => ListScheduleMilestones::route('/'),
            'create' => CreateScheduleMilestone::route('/create'),
        ];
    }
}
