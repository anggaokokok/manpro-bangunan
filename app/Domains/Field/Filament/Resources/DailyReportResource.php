<?php

namespace App\Domains\Field\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Filament\Resources\Pages\CreateDailyReport;
use App\Domains\Field\Filament\Resources\Pages\EditDailyReport;
use App\Domains\Field\Filament\Resources\Pages\ListDailyReports;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource laporan harian: catatan lapangan satu proyek satu
 * hari dengan baris manpower & equipment, lifecycle
 * Draft -> Submitted -> Locked (Locked hanya lewat finalisasi
 * approval Task 5; tidak ada aksi lock di resource ini).
 *
 * Pembuatan berjalan lewat CreateDailyReport yang memanggil
 * DailyReportService::create (form UI tidak pernah mengirim
 * `client_uuid` — itu milik sinkronisasi Task 6); halaman edit
 * hanya untuk Draft dan memanggil updateDraft (mengganti
 * seluruh baris). Aksi tabel `submit` (Draft + can update)
 * memanggil service yang sama; service yang memeriksa
 * ensureOpen(report_date) sebelum posting. Form tidak pernah
 * menulis model langsung.
 *
 * Pilihan worker/subkon/equipment pada repeater terfilter aktif
 * untuk scope proyek terpilih (se-company; branch master null
 * atau sama dengan branch proyek) lewat closure query/opsi;
 * service tetap memeriksa ulang semuanya. Bila proyek belum
 * terpilih, opsi jatuh ke scope lenient aktor (pola resource
 * lain).
 *
 * Tidak ada aksi generik delete: laporan salah tanggal
 * dikoreksi lewat updateDraft selagi Draft. Daftar mengikuti
 * semantik baca lenient entitas baru: aktor platform tanpa
 * filter; aktor terikat hanya company-nya, dan bila terikat
 * cabang hanya baris branch-nya sendiri atau baris level
 * company (branch null). Jalur tulis strict di service/policy.
 */
class DailyReportResource extends Resource
{
    protected static ?string $model = DailyReport::class;

    protected static string|UnitEnum|null $navigationGroup = 'Lapangan & Progres';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocument;

    protected static ?int $navigationSort = 1;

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
     * Petakan kode exception domain DailyReportService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            'DAILY_REPORT_DUPLICATE_DATE' => 'report_date',
            'DAILY_REPORT_NOT_DRAFT' => 'status',
            'MANPOWER_WORKER_NOT_USABLE', 'MANPOWER_SUBCONTRACTOR_NOT_USABLE', 'MANPOWER_DUPLICATE_WORKER' => 'manpower_entries',
            'EQUIPMENT_NOT_USABLE' => 'equipment_entries',
            default => 'report_date',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Laporan harian tidak dapat dibuat/diubah untuk proyek Closed.',
            'DAILY_REPORT_DUPLICATE_DATE' => 'Sudah ada laporan harian untuk proyek dan tanggal ini.',
            'DAILY_REPORT_NOT_DRAFT' => 'Isi laporan hanya dapat diubah selama berstatus Draft.',
            'MANPOWER_WORKER_NOT_USABLE' => 'Pekerja tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'MANPOWER_SUBCONTRACTOR_NOT_USABLE' => 'Subkontraktor tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'MANPOWER_DUPLICATE_WORKER' => 'Pekerja yang sama tidak boleh dua kali dalam satu laporan.',
            'EQUIPMENT_NOT_USABLE' => 'Equipment tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data laporan harian tidak valid.'],
        ]);
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat
     * menyajikan string Y-m-d maupun instance DateTime) menjadi
     * string Y-m-d untuk service; kosong menjadi null.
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
     * Petakan state repeater form `manpower_entries` menjadi
     * daftar baris bentuk service (dipakai halaman create dan
     * edit). Nilai sumber kosong menjadi null agar service
     * dapat menegakkan tepat satu sumber per baris.
     *
     * @return list<array<string, mixed>>
     */
    public static function mapFormManpower(mixed $rawEntries): array
    {
        if (! is_array($rawEntries)) {
            return [];
        }

        $entries = [];

        foreach (array_values($rawEntries) as $item) {
            if (! is_array($item)) {
                $entries[] = $item;

                continue;
            }

            $entries[] = [
                'worker_id' => isset($item['worker_id']) && $item['worker_id'] !== '' ? $item['worker_id'] : null,
                'subcontractor_id' => isset($item['subcontractor_id']) && $item['subcontractor_id'] !== '' ? $item['subcontractor_id'] : null,
                'headcount' => $item['headcount'] ?? null,
                'trade' => $item['trade'] ?? null,
                'notes' => $item['notes'] ?? null,
            ];
        }

        return $entries;
    }

    /**
     * Petakan state repeater form `equipment_entries` menjadi
     * daftar baris bentuk service (dipakai halaman create dan
     * edit).
     *
     * @return list<array<string, mixed>>
     */
    public static function mapFormEquipment(mixed $rawEntries): array
    {
        if (! is_array($rawEntries)) {
            return [];
        }

        $entries = [];

        foreach (array_values($rawEntries) as $item) {
            if (! is_array($item)) {
                $entries[] = $item;

                continue;
            }

            $entries[] = [
                'equipment_id' => $item['equipment_id'] ?? null,
                'operating_hours' => $item['operating_hours'] ?? null,
                'notes' => $item['notes'] ?? null,
            ];
        }

        return $entries;
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
            // Opsi hanya proyek tidak Closed dalam scope lenient
            // aktor (company aktor wajib; aktor terikat cabang
            // hanya proyek cabangnya sendiri atau level company;
            // platform tanpa filter scope). Service tetap memeriksa
            // ulang scope strict + Closed sebelum tulis apa pun.
            $query->where('status', '!=', Project::STATUS_CLOSED);

            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);

                if ($actor->branch_id !== null) {
                    $actorBranchId = (int) $actor->branch_id;

                    $query->where(static function (Builder $query) use ($actorBranchId): void {
                        $query->whereNull('branch_id')
                            ->orWhere('branch_id', $actorBranchId);
                    });
                }
            }

            return $query;
        };

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $projectScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->disabledOn('edit')
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang laporan mengikuti proyek; proyek tidak dapat diubah lewat edit.'),
                DatePicker::make('report_date')
                    ->label('Tanggal laporan')
                    ->required()
                    ->helperText('Format Y-m-d. Satu laporan per proyek per tanggal.'),
                TextInput::make('weather')
                    ->label('Cuaca')
                    ->nullable()
                    ->maxLength(255),
                Textarea::make('work_summary')
                    ->label('Ringkasan pekerjaan')
                    ->nullable(),
                Textarea::make('obstacles')
                    ->label('Kendala lapangan')
                    ->nullable(),
                Textarea::make('instructions')
                    ->label('Instruksi lapangan')
                    ->nullable(),
                Repeater::make('manpower_entries')
                    ->label('Manpower harian')
                    ->schema([
                        Select::make('worker_id')
                            ->label('Pekerja')
                            ->options(static function (Get $get): array {
                                return static::workerOptionsForProject(static::relatedProjectId($get));
                            })
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Isi salah satu: pekerja atau subkontraktor. Hanya yang aktif dan se-scope proyek.'),
                        Select::make('subcontractor_id')
                            ->label('Subkontraktor')
                            ->options(static function (Get $get): array {
                                return static::subcontractorOptionsForProject(static::relatedProjectId($get));
                            })
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Isi salah satu: pekerja atau subkontraktor. Hanya yang aktif dan se-scope proyek.'),
                        TextInput::make('headcount')
                            ->label('Jumlah')
                            ->numeric()
                            ->default(1)
                            ->helperText('Pekerja individual wajib 1; subkon = jumlah kru (minimal 1).'),
                        TextInput::make('trade')
                            ->label('Peran/kru')
                            ->nullable()
                            ->maxLength(255),
                        TextInput::make('notes')
                            ->label('Catatan baris')
                            ->nullable()
                            ->maxLength(255),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Repeater::make('equipment_entries')
                    ->label('Equipment harian')
                    ->schema([
                        Select::make('equipment_id')
                            ->label('Equipment')
                            ->options(static function (Get $get): array {
                                return static::equipmentOptionsForProject(static::relatedProjectId($get));
                            })
                            ->required()
                            ->searchable()
                            ->preload()
                            ->helperText('Hanya equipment aktif yang se-scope dengan proyek terpilih.'),
                        TextInput::make('operating_hours')
                            ->label('Jam operasi')
                            ->numeric()
                            ->step(0.01)
                            ->required()
                            ->helperText('Lebih dari 0 dan paling banyak 24, paling banyak 2 digit desimal.'),
                        TextInput::make('notes')
                            ->label('Catatan baris')
                            ->nullable()
                            ->maxLength(255),
                    ])
                    ->columns(2)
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
                    ->placeholder('Level company')
                    ->searchable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('report_date')
                    ->label('Tanggal laporan')
                    ->date()
                    ->sortable(),
                TextColumn::make('reporter.name')
                    ->label('Pelapor')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        DailyReport::STATUS_SUBMITTED => 'success',
                        DailyReport::STATUS_LOCKED => 'gray',
                        default => 'primary',
                    }),
                TextColumn::make('submitted_at')
                    ->label('Diajukan pada')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                EditAction::make()
                    ->visible(static function (DailyReport $record): bool {
                        $user = auth()->user();

                        return $record->status === DailyReport::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    }),
                Action::make('submit')
                    ->label('Ajukan')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(static function (DailyReport $record): bool {
                        $user = auth()->user();

                        return $record->status === DailyReport::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (DailyReport $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): DailyReport => app(DailyReportService::class)
                                ->submit((int) $record->getKey(), $actor),
                            'Laporan harian berhasil diajukan.',
                        );
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListDailyReports::route('/'),
            'create' => CreateDailyReport::route('/create'),
            'edit' => EditDailyReport::route('/{record}/edit'),
        ];
    }

    /**
     * Id proyek yang dipilih pada form root dari konteks field
     * di dalam item repeater (`manpower_entries.{key}.<field>`);
     * null bila belum terpilih — pemanggil jatuh ke scope
     * lenient aktor.
     */
    private static function relatedProjectId(Get $get): ?int
    {
        $projectId = $get('../../project_id');

        if ($projectId === null || $projectId === '') {
            $projectId = $get('project_id');
        }

        return is_numeric($projectId) ? (int) $projectId : null;
    }

    /**
     * Opsi pekerja aktif untuk scope proyek terpilih.
     *
     * @return array<int, string>
     */
    private static function workerOptionsForProject(?int $projectId): array
    {
        return static::usableMasterOptions(Worker::class, $projectId);
    }

    /**
     * Opsi subkon aktif untuk scope proyek terpilih.
     *
     * @return array<int, string>
     */
    private static function subcontractorOptionsForProject(?int $projectId): array
    {
        return static::usableMasterOptions(Subcontractor::class, $projectId);
    }

    /**
     * Opsi equipment aktif untuk scope proyek terpilih.
     *
     * @return array<int, string>
     */
    private static function equipmentOptionsForProject(?int $projectId): array
    {
        return static::usableMasterOptions(Equipment::class, $projectId);
    }

    /**
     * Opsi master aktif (tanpa trashed) yang kompatibel dengan
     * proyek terpilih: se-company proyek dan branch_id null
     * atau sama dengan branch proyek. Tanpa proyek terpilih,
     * scope lenient aktor. Service tetap memeriksa ulang
     * semuanya sebelum tulis apa pun.
     *
     * @param  class-string<Model>  $modelClass
     * @return array<int, string>
     */
    private static function usableMasterOptions(string $modelClass, ?int $projectId): array
    {
        $query = $modelClass::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id');

        $project = $projectId !== null
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($projectId)
            : null;

        if ($project !== null) {
            $query->where('company_id', (int) $project->company_id);

            if ($project->branch_id !== null) {
                $projectBranchId = (int) $project->branch_id;

                $query->where(static function (Builder $query) use ($projectBranchId): void {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $projectBranchId);
                });
            } else {
                $query->whereNull('branch_id');
            }
        } else {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);

                if ($actor->branch_id !== null) {
                    $actorBranchId = (int) $actor->branch_id;

                    $query->where(static function (Builder $query) use ($actorBranchId): void {
                        $query->whereNull('branch_id')
                            ->orWhere('branch_id', $actorBranchId);
                    });
                }
            }
        }

        return $query->get()
            ->mapWithKeys(static fn (Model $master): array => [
                (int) $master->getKey() => trim((string) $master->getAttribute('code')).' — '.trim((string) $master->getAttribute('name')),
            ])
            ->all();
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
                ->title('Data laporan harian tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(static::domainExceptionTitle($e))
                ->danger()
                ->send();
        }
    }

    /**
     * Judul notifikasi manusiawi untuk kode exception domain
     * DailyReportService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; laporan tidak dapat diubah.',
            'DAILY_REPORT_NOT_DRAFT' => 'Isi laporan hanya dapat diubah selama berstatus Draft.',
            'DAILY_REPORT_DUPLICATE_DATE' => 'Sudah ada laporan harian untuk proyek dan tanggal ini.',
            'PERIOD_CLOSED' => 'Periode tanggal laporan sudah Closed; pengajuan ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal laporan belum terdefinisi; pengajuan ditolak.',
            'MANPOWER_WORKER_NOT_USABLE' => 'Pekerja tidak dapat dipakai untuk proyek ini.',
            'MANPOWER_SUBCONTRACTOR_NOT_USABLE' => 'Subkontraktor tidak dapat dipakai untuk proyek ini.',
            'MANPOWER_DUPLICATE_WORKER' => 'Pekerja yang sama tidak boleh dua kali dalam satu laporan.',
            'EQUIPMENT_NOT_USABLE' => 'Equipment tidak dapat dipakai untuk proyek ini.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service laporan harian.',
        };
    }
}
