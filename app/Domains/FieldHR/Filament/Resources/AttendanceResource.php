<?php

namespace App\Domains\FieldHR\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\DailyReport;
use App\Domains\FieldHR\Filament\Resources\Pages\CreateAttendance;
use App\Domains\FieldHR\Filament\Resources\Pages\EditAttendance;
use App\Domains\FieldHR\Filament\Resources\Pages\ListAttendances;
use App\Domains\FieldHR\Filament\Resources\Pages\ViewAttendance;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource attendance: form create/update (proyek
 * mengecualikan Closed, tanggal kerja, status empat nilai,
 * tepat satu sumber worker/subkon aktif terfilter closure
 * query, headcount, trade, tautan laporan opsional
 * proyek+tanggal terpilih) memanggil AttendanceService.
 * Entitas ini berdiri sendiri dari manpower laporan harian
 * (ruling C-6): resource ini tidak membaca/menulis
 * ManpowerEntry sama sekali.
 *
 * Daftar mengikuti semantik baca lenient entitas baru:
 * aktor platform tanpa filter; aktor terikat hanya
 * company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch
 * null). Record proyek Closed tetap terbaca sebagai
 * histori; service tetap memeriksa ulang scope strict +
 * Closed + periode sebelum tulis.
 */
class AttendanceResource extends Resource
{
    protected static ?string $model = Attendance::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 8;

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
     * Petakan kode exception domain AttendanceService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola
     * ToolboxMeetingResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED', 'ATTENDANCE_DUPLICATE' => 'work_date',
            'ATTENDANCE_WORKER_NOT_USABLE' => 'worker_id',
            'ATTENDANCE_SUBCONTRACTOR_NOT_USABLE' => 'subcontractor_id',
            'ATTENDANCE_DAILY_REPORT_MISMATCH' => 'daily_report_id',
            default => 'project_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Attendance tidak dapat dicatat untuk proyek Closed.',
            'PERIOD_CLOSED' => 'Periode tanggal sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal belum terdefinisi; transaksi ditolak.',
            'ATTENDANCE_DUPLICATE' => 'Worker/subkontraktor ini sudah memiliki catatan attendance pada tanggal tersebut.',
            'ATTENDANCE_WORKER_NOT_USABLE' => 'Worker tidak aktif atau berada di luar scope proyek.',
            'ATTENDANCE_SUBCONTRACTOR_NOT_USABLE' => 'Subkontraktor tidak aktif atau berada di luar scope proyek.',
            'ATTENDANCE_DAILY_REPORT_MISMATCH' => 'Laporan harian tertaut harus satu proyek dan satu tanggal dengan attendance.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data attendance tidak valid.'],
        ]);
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat
     * menyajikan string Y-m-d maupun instance DateTime)
     * menjadi string Y-m-d untuk service; kosong menjadi null.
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

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', static function (Builder $query): Builder {
                        // Opsi hanya proyek tidak Closed dalam scope
                        // lenient aktor (platform tanpa filter).
                        // Service tetap memeriksa ulang scope strict
                        // + Closed + periode sebelum tulis apa pun.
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
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang attendance mengikuti proyek.'),
                DatePicker::make('work_date')
                    ->label('Tanggal kerja')
                    ->required()
                    ->live()
                    ->helperText('Format Y-m-d; periode tanggal ini diperiksa.'),
                Select::make('status')
                    ->label('Status kehadiran')
                    ->options([
                        Attendance::STATUS_PRESENT => 'Present (Hadir)',
                        Attendance::STATUS_ABSENT => 'Absent (Tidak hadir)',
                        Attendance::STATUS_SICK => 'Sick (Sakit)',
                        Attendance::STATUS_LEAVE => 'Leave (Izin/cuti)',
                    ])
                    ->required()
                    ->helperText('Status apa pun adalah catatan terposting yang sah.'),
                Select::make('worker_id')
                    ->label('Worker')
                    ->options(static fn (Get $get): array => self::workerOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Isi worker ATAU subkontraktor — tepat satu. Hanya worker aktif se-scope proyek.'),
                Select::make('subcontractor_id')
                    ->label('Subkontraktor')
                    ->options(static fn (Get $get): array => self::subcontractorOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Isi subkontraktor ATAU worker — tepat satu. Hanya subkon aktif se-scope proyek.'),
                TextInput::make('headcount')
                    ->label('Headcount')
                    ->numeric()
                    ->nullable()
                    ->helperText('Worker selalu 1. Subkon wajib bilangan bulat ≥ 1 (ukuran kru).'),
                TextInput::make('trade')
                    ->label('Trade / peran')
                    ->nullable(),
                Select::make('daily_report_id')
                    ->label('Laporan harian tertaut (opsional)')
                    ->options(static fn (Get $get): array => self::dailyReportOptionsForProjectAndDate($get('project_id'), $get('work_date')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya laporan proyek + tanggal terpilih. Murni penelusuran — kosong tetap sah.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('work_date')
                    ->label('Tanggal kerja')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status kehadiran')
                    ->placeholder('-'),
                TextEntry::make('worker.name')
                    ->label('Worker')
                    ->placeholder('-'),
                TextEntry::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->placeholder('-'),
                TextEntry::make('headcount')
                    ->label('Headcount')
                    ->placeholder('-'),
                TextEntry::make('trade')
                    ->label('Trade / peran')
                    ->placeholder('-'),
                TextEntry::make('dailyReport.report_date')
                    ->label('Tanggal laporan tertaut')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('recorder.name')
                    ->label('Dicatat oleh')
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('created_at')
                    ->label('Dibuat pada')
                    ->dateTime()
                    ->placeholder('-'),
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
                TextColumn::make('work_date')
                    ->label('Tanggal kerja')
                    ->date()
                    ->sortable(),
                TextColumn::make('worker.name')
                    ->label('Worker')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->label('Status')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('headcount')
                    ->label('Headcount')
                    ->sortable(),
                TextColumn::make('recorder.name')
                    ->label('Dicatat oleh')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                ViewAction::make(),
                EditAction::make(),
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
            'index' => ListAttendances::route('/'),
            'create' => CreateAttendance::route('/create'),
            'view' => ViewAttendance::route('/{record}'),
            'edit' => EditAttendance::route('/{record}/edit'),
        ];
    }

    /**
     * Opsi worker aktif se-scope proyek terpilih (tanpa
     * proyek terpilih: company/branch aktor; platform tanpa
     * filter). Service tetap memeriksa ulang usability
     * master se-scope proyek sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function workerOptionsForProject(mixed $projectId): array
    {
        $query = Worker::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id');

        self::applyMasterScope($query, $projectId);

        return $query->get()
            ->mapWithKeys(static fn (Worker $worker): array => [
                (int) $worker->id => trim((string) $worker->name) !== '' ? trim((string) $worker->name) : (string) $worker->code,
            ])
            ->all();
    }

    /**
     * Opsi subkon aktif se-scope proyek terpilih.
     *
     * @return array<int, string>
     */
    private static function subcontractorOptionsForProject(mixed $projectId): array
    {
        $query = Subcontractor::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id');

        self::applyMasterScope($query, $projectId);

        return $query->get()
            ->mapWithKeys(static fn (Subcontractor $subcontractor): array => [
                (int) $subcontractor->id => trim((string) $subcontractor->name) !== '' ? trim((string) $subcontractor->name) : (string) $subcontractor->code,
            ])
            ->all();
    }

    /**
     * Filter company/branch master mengikuti proyek terpilih
     * (branch master null atau sama dengan branch proyek —
     * pemeriksaan usability service). Tanpa proyek: company/
     * branch aktor; aktor platform tanpa filter.
     *
     * @param  Builder<Worker>|Builder<Subcontractor>  $query
     */
    private static function applyMasterScope(Builder $query, mixed $projectId): void
    {
        $project = is_numeric($projectId) && (int) $projectId > 0
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find((int) $projectId)
            : null;
        $actor = auth()->user();

        $companyId = $project !== null
            ? (int) $project->company_id
            : ($actor instanceof User && $actor->company_id !== null ? (int) $actor->company_id : null);
        $branchId = $project !== null
            ? ($project->branch_id !== null ? (int) $project->branch_id : null)
            : ($actor instanceof User && $actor->branch_id !== null ? (int) $actor->branch_id : null);
        $hasBranchScope = $project !== null || ($actor instanceof User && $actor->company_id !== null);

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        if ($hasBranchScope) {
            if ($branchId !== null) {
                $query->where(static function (Builder $query) use ($branchId): void {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branchId);
                });
            } else {
                $query->whereNull('branch_id');
            }
        }
    }

    /**
     * Opsi laporan harian proyek + tanggal terpilih (tanpa
     * keduanya: kosong). Tautan murni penelusuran; service
     * memeriksa ulang proyek + tanggal sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function dailyReportOptionsForProjectAndDate(mixed $projectId, mixed $workDate): array
    {
        $date = self::normalizeFormDate($workDate);

        if (! is_numeric($projectId) || (int) $projectId <= 0 || $date === null || $date === '') {
            return [];
        }

        return DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $projectId)
            ->whereDate('report_date', $date)
            ->orderBy('report_date')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (DailyReport $report): array => [
                (int) $report->id => $report->report_date->format('Y-m-d').' — '.$report->status,
            ])
            ->all();
    }
}
