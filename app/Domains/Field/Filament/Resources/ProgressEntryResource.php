<?php

namespace App\Domains\Field\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Filament\Resources\Pages\CreateProgressEntry;
use App\Domains\Field\Filament\Resources\Pages\EditProgressEntry;
use App\Domains\Field\Filament\Resources\Pages\ListProgressEntries;
use App\Domains\Field\Filament\Resources\Pages\ViewProgressEntry;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource pencatatan progres: volume periode per RabItem di
 * bawah laporan harian Draft. Lifecycle entry Draft ->
 * Submitted -> Approved hanya bergerak lewat service Task 2
 * (create/updateDraft) serta submit/approval kelompok Task 4-5;
 * resource ini tidak menjalankan transisi apa pun selain
 * create/edit Draft lewat ProgressEntryService.
 *
 * Form create: laporan (opsi hanya laporan Draft milik aktor
 * se-scope lenient; proyek Closed dikecualikan), select
 * RabItem terfilter revisi Approved dari proyek laporan
 * terpilih, progress_date default mengikuti tanggal laporan
 * terpilih, period_volume, measured_by (select user
 * se-company proyek; kosong = aktor), notes, dan field berkas
 * bukti Task 3 (backup_quantity, photo_before, photo_during,
 * photo_after — masing-masing opsional pada Draft; halaman
 * memanggil ProgressEvidenceService::attachEvidence per berkas
 * terisi sesudah entry tersimpan, kelengkapan ditegakkan gate
 * §7.2 bukan form). Form tidak pernah menulis model langsung
 * dan tidak pernah mengirim `client_uuid` (milik sinkronisasi
 * Task 6). Halaman view menampilkan attachments() per tipe
 * beserta statusnya.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau
 * baris level company (branch null). Jalur tulis strict di
 * service/policy. Tidak ada aksi generik delete: entry salah
 * dicatat dikoreksi lewat updateDraft selagi Draft (pola
 * DailyReportResource).
 */
class ProgressEntryResource extends Resource
{
    protected static ?string $model = ProgressEntry::class;

    protected static string|UnitEnum|null $navigationGroup = 'Lapangan & Progres';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static ?int $navigationSort = 2;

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
     * Petakan kode exception domain ProgressEntryService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROGRESS_RAB_ITEM_MISMATCH', 'RAB_REVISION_NOT_APPROVED' => 'rab_item_id',
            'PROGRESS_VOLUME_EXCEEDED' => 'period_volume',
            'PROJECT_CLOSED', 'PROGRESS_REPORT_NOT_DRAFT', 'PROGRESS_ENTRY_NOT_DRAFT', 'PROGRESS_EVIDENCE_NOT_ATTACHABLE' => 'daily_report_id',
            default => 'daily_report_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Pencatatan progres tidak dapat dibuat/diubah untuk proyek Closed.',
            'PROGRESS_REPORT_NOT_DRAFT' => 'Pencatatan progres hanya dapat dibuat pada laporan berstatus Draft.',
            'PROGRESS_ENTRY_NOT_DRAFT' => 'Pencatatan progres hanya dapat diubah selama berstatus Draft.',
            'PROGRESS_EVIDENCE_NOT_ATTACHABLE' => 'Bukti progres hanya dapat dilampirkan pada entry Draft di laporan Draft/Submitted.',
            'PROGRESS_RAB_ITEM_MISMATCH' => 'Item RAB tidak ditemukan atau bukan milik proyek laporan terpilih.',
            'RAB_REVISION_NOT_APPROVED' => 'Item RAB hanya dapat diprogreskan dari revisi yang sudah Approved.',
            'PROGRESS_VOLUME_EXCEEDED' => 'Volume periode melampaui volume RAB item (termasuk reservasi Draft/Submitted/Approved lain).',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data progres tidak valid.'],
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

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('daily_report_id')
                    ->label('Laporan harian')
                    ->options(static function (): array {
                        return static::draftReportOptions();
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->afterStateUpdated(static function (Set $set, mixed $state): void {
                        // progress_date default mengikuti tanggal
                        // laporan yang dipilih (service tetap
                        // memparse ketat Y-m-d).
                        $set('progress_date', static::reportDateForSelection($state));
                    })
                    ->helperText('Hanya laporan Draft di scope Anda (proyek belum Closed).'),
                Select::make('rab_item_id')
                    ->label('Item RAB')
                    ->options(static function (Get $get): array {
                        return static::approvedItemOptionsForReport($get('daily_report_id'));
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya item dari revisi Approved milik proyek laporan terpilih.'),
                DatePicker::make('progress_date')
                    ->label('Tanggal progres')
                    ->required()
                    ->helperText('Format Y-m-d; default mengikuti tanggal laporan.'),
                TextInput::make('period_volume')
                    ->label('Volume periode')
                    ->numeric()
                    ->required()
                    ->helperText('Lebih dari 0, paling banyak 4 digit desimal; tidak boleh melampaui sisa volume RAB item.'),
                Select::make('measured_by')
                    ->label('Pengukur')
                    ->options(static function (Get $get): array {
                        return static::measurerOptionsForReport($get('daily_report_id'));
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Kosong = Anda sendiri (aktor). Hanya pengguna se-company dengan proyek.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable(),
                FileUpload::make('backup_quantity')
                    ->label('Backup kuantitas')
                    ->disk('s3')
                    ->storeFileNamesIn('backup_quantity_names')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(20480)
                    ->nullable()
                    ->helperText('Opsional pada Draft; wajib ada sebagai bukti gate saat pengajuan opname. Hanya PDF/JPEG/PNG/XLS/XLSX, maksimum 20 MB.'),
                FileUpload::make('photo_before')
                    ->label('Foto sebelum')
                    ->disk('s3')
                    ->storeFileNamesIn('photo_before_names')
                    ->acceptedFileTypes(['image/jpeg', 'image/png'])
                    ->maxSize(10240)
                    ->nullable()
                    ->helperText('Opsional pada Draft; wajib hanya pada entry pertama per item RAB. Hanya JPEG/PNG, maksimum 10 MB.'),
                FileUpload::make('photo_during')
                    ->label('Foto selama')
                    ->disk('s3')
                    ->storeFileNamesIn('photo_during_names')
                    ->acceptedFileTypes(['image/jpeg', 'image/png'])
                    ->maxSize(10240)
                    ->nullable()
                    ->helperText('Opsional pada Draft; wajib ada sebagai bukti gate saat pengajuan opname. Hanya JPEG/PNG, maksimum 10 MB.'),
                FileUpload::make('photo_after')
                    ->label('Foto sesudah')
                    ->disk('s3')
                    ->storeFileNamesIn('photo_after_names')
                    ->acceptedFileTypes(['image/jpeg', 'image/png'])
                    ->maxSize(10240)
                    ->nullable()
                    ->helperText('Opsional pada Draft; wajib ada sebagai bukti gate saat pengajuan opname. Hanya JPEG/PNG, maksimum 10 MB.'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('rabItem.code')
                    ->label('Item RAB')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('dailyReport.report_date')
                    ->label('Tanggal laporan')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('progress_date')
                    ->label('Tanggal progres')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('period_volume')
                    ->label('Volume periode')
                    ->numeric(4),
                TextEntry::make('cumulative_volume')
                    ->label('Kumulatif Approved')
                    ->numeric(4)
                    ->placeholder('-'),
                TextEntry::make('measurer.name')
                    ->label('Pengukur')
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        ProgressEntry::STATUS_APPROVED => 'success',
                        ProgressEntry::STATUS_SUBMITTED => 'warning',
                        default => 'primary',
                    }),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('attachments')
                    ->label('Bukti progres')
                    ->schema([
                        TextEntry::make('type')
                            ->label('Tipe bukti')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('register_number')
                            ->label('Nomor register')
                            ->placeholder('-'),
                        TextEntry::make('original_name')
                            ->label('Nama file')
                            ->placeholder('-'),
                        TextEntry::make('revision_number')
                            ->label('Revisi')
                            ->numeric()
                            ->placeholder('-'),
                    ])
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
                TextColumn::make('dailyReport.report_date')
                    ->label('Tanggal laporan')
                    ->date()
                    ->sortable(),
                TextColumn::make('rabItem.code')
                    ->label('Item RAB')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('progress_date')
                    ->label('Tanggal progres')
                    ->date()
                    ->sortable(),
                TextColumn::make('period_volume')
                    ->label('Volume periode')
                    ->numeric(decimalPlaces: 4)
                    ->sortable(),
                TextColumn::make('cumulative_volume')
                    ->label('Kumulatif Approved')
                    ->numeric(decimalPlaces: 4)
                    ->placeholder('-'),
                TextColumn::make('measurer.name')
                    ->label('Pengukur')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        ProgressEntry::STATUS_APPROVED => 'success',
                        ProgressEntry::STATUS_SUBMITTED => 'warning',
                        default => 'primary',
                    }),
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
                EditAction::make()
                    ->visible(static function (ProgressEntry $record): bool {
                        $user = auth()->user();

                        return $record->status === ProgressEntry::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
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
            'index' => ListProgressEntries::route('/'),
            'create' => CreateProgressEntry::route('/create'),
            'view' => ViewProgressEntry::route('/{record}'),
            'edit' => EditProgressEntry::route('/{record}/edit'),
        ];
    }

    /**
     * Tanggal laporan (Y-m-d) untuk id laporan terpilih pada
     * form; null bila belum/tidak valid terpilih.
     */
    private static function reportDateForSelection(mixed $reportId): ?string
    {
        $report = static::findReport((int) $reportId);

        if ($report === null || $report->report_date === null) {
            return null;
        }

        return $report->report_date->format('Y-m-d');
    }

    private static function findReport(mixed $reportId): ?DailyReport
    {
        if (! is_numeric($reportId) || (int) $reportId <= 0) {
            return null;
        }

        return DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $reportId);
    }

    /**
     * Opsi laporan Draft untuk scope lenient aktor pada proyek
     * yang belum Closed. Service tetap memeriksa ulang scope
     * strict + status Draft + Closed sebelum tulis apa pun.
     *
     * @return array<int, string>
     */
    private static function draftReportOptions(): array
    {
        $query = DailyReport::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('status', DailyReport::STATUS_DRAFT)
            ->whereHas('project', static fn (Builder $query): Builder => $query->where('status', '!=', Project::STATUS_CLOSED))
            ->orderByDesc('report_date')
            ->orderByDesc('id');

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

        return $query->get()
            ->mapWithKeys(static function (DailyReport $report): array {
                $label = $report->report_date !== null ? $report->report_date->format('Y-m-d') : '-';
                $projectCode = trim((string) ($report->project?->code ?? ''));

                return [(int) $report->id => $projectCode !== '' ? "{$label} — {$projectCode}" : $label];
            })
            ->all();
    }

    /**
     * Opsi RabItem dari revisi Approved milik proyek laporan
     * terpilih (tanpa trashed di kedua sisi). Service tetap
     * memeriksa ulang mismatch + status revisi sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function approvedItemOptionsForReport(mixed $reportId): array
    {
        $report = static::findReport($reportId);

        if ($report === null) {
            return [];
        }

        $approvedRevisionIds = RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $report->project_id)
            ->where('status', RabRevision::STATUS_APPROVED)
            ->pluck('id');

        if ($approvedRevisionIds->isEmpty()) {
            return [];
        }

        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $report->project_id)
            ->whereIn('rab_revision_id', $approvedRevisionIds->all())
            ->orderBy('code')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (RabItem $item): array => [
                (int) $item->id => trim((string) $item->code).' — '.trim((string) $item->name),
            ])
            ->all();
    }

    /**
     * Opsi pengukur: pengguna se-company dengan proyek laporan
     * terpilih (tanpa laporan terpilih: company aktor; aktor
     * platform tanpa filter). Model User tidak memakai
     * SoftDeletes, jadi tanpa whereNull deleted_at. Service
     * tetap memeriksa ulang se-company proyek sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function measurerOptionsForReport(mixed $reportId): array
    {
        $query = User::query()
            ->withoutGlobalScopes()
            ->orderBy('name')
            ->orderBy('id');

        $report = static::findReport($reportId);
        $actor = auth()->user();

        $companyId = $report !== null
            ? (int) $report->company_id
            : ($actor instanceof User && $actor->company_id !== null ? (int) $actor->company_id : null);

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        return $query->get()
            ->mapWithKeys(static fn (User $user): array => [
                (int) $user->id => trim((string) $user->name),
            ])
            ->all();
    }
}
