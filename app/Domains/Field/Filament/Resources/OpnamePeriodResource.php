<?php

namespace App\Domains\Field\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Filament\Resources\Pages\CreateOpnamePeriod;
use App\Domains\Field\Filament\Resources\Pages\ListOpnamePeriods;
use App\Domains\Field\Filament\Resources\Pages\ViewOpnamePeriod;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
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
 * Resource kelompok opname per periode: header Draft hasil
 * create lewat OpnamePeriodService, halaman view menampilkan
 * entry anggota dengan aksi tambah/kurangi entry dan aksi
 * submit approval (halaman view; aksi tabel submit_approval
 * yang sama). Lifecycle Draft -> Submitted hanya lewat
 * OpnamePeriodService::submitForApproval; Approved/Rejected
 * adalah finalisasi handler Task 5 (belum didaftarkan di task
 * ini) — tidak ada aksi approve/reject di resource ini.
 * Form tidak pernah menulis model langsung.
 *
 * Pilihan proyek pada form create mengecualikan proyek Closed
 * dalam scope lenient aktor (pola DailyReportResource); service
 * tetap memeriksa ulang scope strict + Closed + overlap +
 * tanggal ketat sebelum nomor dialokasikan. Opsi entry layak
 * kelompok pada halaman view terfilter presentasi (Draft,
 * belum berkelompok, proyek sama, laporan Submitted, tanggal
 * dalam rentang); penegakan tetap di service.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau
 * baris level company (branch null). Jalur tulis strict di
 * service/policy. Tidak ada aksi generik delete.
 */
class OpnamePeriodResource extends Resource
{
    protected static ?string $model = OpnamePeriod::class;

    protected static string|UnitEnum|null $navigationGroup = 'Lapangan & Progres';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDateRange;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'number';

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
     * Petakan kode exception domain OpnamePeriodService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            'OPNAME_PERIOD_OVERLAP' => 'period_start',
            default => 'period_start',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Kelompok opname tidak dapat dibuat untuk proyek Closed.',
            'OPNAME_PERIOD_OVERLAP' => 'Rentang periode tumpang tindih dengan kelompok opname lain pada proyek ini.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data kelompok opname tidak valid.'],
        ]);
    }

    /**
     * Judul notifikasi manusiawi untuk kode exception domain
     * OpnamePeriodService pada aksi halaman/table; kode tak
     * dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; kelompok opname tidak dapat diubah/diajukan.',
            'OPNAME_PERIOD_NOT_EDITABLE' => 'Entry hanya dapat ditambah/dikurangi pada kelompok Draft/Rejected.',
            'OPNAME_PERIOD_NOT_SUBMITTABLE' => 'Kelompok yang sudah Approved tidak dapat diajukan ulang.',
            'OPNAME_PERIOD_EMPTY' => 'Kelompok opname wajib berisi minimal satu entry untuk diajukan.',
            'OPNAME_PERIOD_OVERLAP' => 'Rentang periode tumpang tindih dengan kelompok opname lain pada proyek ini.',
            'PROGRESS_ENTRY_PROJECT_MISMATCH' => 'Entry bukan milik proyek kelompok opname ini.',
            'PROGRESS_ENTRY_ALREADY_GROUPED' => 'Entry sudah berkelompok atau tidak lagi Draft.',
            'PROGRESS_REPORT_NOT_SUBMITTED' => 'Entry hanya dapat dikelompokkan dari laporan harian Submitted.',
            'PROGRESS_DATE_OUTSIDE_OPNAME_PERIOD' => 'Tanggal progres entry berada di luar rentang periode opname.',
            'RAB_REVISION_NOT_APPROVED' => 'Revisi induk item RAB tidak lagi Approved.',
            'PROGRESS_BACKUP_REQUIRED' => 'Backup kuantitas entry belum terpenuhi.',
            'PROGRESS_PHOTO_DURING_REQUIRED' => 'Foto selama entry belum terpenuhi.',
            'PROGRESS_PHOTO_AFTER_REQUIRED' => 'Foto sesudah entry belum terpenuhi.',
            'PROGRESS_PHOTO_BEFORE_REQUIRED' => 'Foto sebelum wajib pada entry pertama item belum terpenuhi.',
            'SHOP_DRAWING_NOT_APPROVED' => 'Shop drawing item belum Approved.',
            'PERIOD_CLOSED' => 'Periode tanggal progres entry sudah Closed; pengajuan ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal progres entry belum terdefinisi; pengajuan ditolak.',
            'PROGRESS_VOLUME_EXCEEDED' => 'Volume kelompok melampaui volume RAB item (termasuk reservasi lain).',
            'APPROVAL_CHAIN_NOT_CONFIGURED' => 'Rantai approval opname_period belum terkonfigurasi.',
            'APPROVAL_ALREADY_PENDING' => 'Kelompok sudah memiliki pengajuan yang Pending.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service kelompok opname.',
        };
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
     * Opsi entry layak dikelompokkan ke periode ini sebagai
     * filter presentasi: Draft, belum berkelompok, proyek sama,
     * laporan induk Submitted, tanggal progres dalam rentang
     * periode. Penegakan tetap di OpnamePeriodService.
     *
     * @return array<int, string>
     */
    public static function eligibleEntryOptionsForPeriod(OpnamePeriod $period): array
    {
        return ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $period->project_id)
            ->where('status', ProgressEntry::STATUS_DRAFT)
            ->whereNull('opname_period_id')
            ->whereDate('progress_date', '>=', $period->period_start->format('Y-m-d'))
            ->whereDate('progress_date', '<=', $period->period_end->format('Y-m-d'))
            ->whereHas('dailyReport', static fn (Builder $query): Builder => $query->where('status', DailyReport::STATUS_SUBMITTED))
            ->orderBy('progress_date')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (ProgressEntry $entry): array => [
                (int) $entry->id => static::entryOptionLabel($entry),
            ])
            ->all();
    }

    /**
     * Opsi entry anggota kelompok ini untuk aksi keluarkan.
     *
     * @return array<int, string>
     */
    public static function memberEntryOptionsForPeriod(OpnamePeriod $period): array
    {
        return $period->progressEntries()
            ->get()
            ->mapWithKeys(static fn (ProgressEntry $entry): array => [
                (int) $entry->id => static::entryOptionLabel($entry),
            ])
            ->all();
    }

    private static function entryOptionLabel(ProgressEntry $entry): string
    {
        $date = $entry->progress_date !== null ? $entry->progress_date->format('Y-m-d') : '-';
        $itemCode = trim((string) ($entry->rabItem?->code ?? ''));
        $volume = trim((string) ($entry->period_volume ?? ''));

        return "{$date} — {$itemCode} — {$volume}";
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
            // Opsi hanya proyek tidak Closed dalam scope lenient
            // aktor (company aktor wajib; aktor terikat cabang
            // hanya proyek cabangnya sendiri atau level company;
            // platform tanpa filter scope). Service tetap memeriksa
            // ulang scope strict + Closed + overlap sebelum nomor
            // dialokasikan.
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
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang kelompok mengikuti proyek.'),
                Select::make('period_type')
                    ->label('Jenis periode')
                    ->options([
                        OpnamePeriod::PERIOD_TYPE_WEEKLY => 'Weekly',
                        OpnamePeriod::PERIOD_TYPE_MONTHLY => 'Monthly',
                    ])
                    ->required()
                    ->default(OpnamePeriod::PERIOD_TYPE_MONTHLY),
                DatePicker::make('period_start')
                    ->label('Tanggal mulai periode')
                    ->required()
                    ->helperText('Format Y-m-d; tidak boleh tumpang tindih kelompok Draft/Submitted/Approved lain pada proyek yang sama.'),
                DatePicker::make('period_end')
                    ->label('Tanggal akhir periode')
                    ->required()
                    ->helperText('Format Y-m-d; sama dengan atau sesudah tanggal mulai.'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('number')
                    ->label('Nomor opname')
                    ->placeholder('-'),
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('period_type')
                    ->label('Jenis periode')
                    ->placeholder('-'),
                TextEntry::make('period_start')
                    ->label('Tanggal mulai')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('period_end')
                    ->label('Tanggal akhir')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        OpnamePeriod::STATUS_APPROVED => 'success',
                        OpnamePeriod::STATUS_SUBMITTED => 'warning',
                        OpnamePeriod::STATUS_REJECTED => 'danger',
                        default => 'primary',
                    }),
                TextEntry::make('submitter.name')
                    ->label('Pengaju')
                    ->placeholder('-'),
                TextEntry::make('submitted_at')
                    ->label('Diajukan pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('approver.name')
                    ->label('Penyelesai approval')
                    ->placeholder('-'),
                TextEntry::make('approved_at')
                    ->label('Diputus pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('rejection_reason')
                    ->label('Alasan penolakan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('progressEntries')
                    ->label('Entry progres anggota')
                    ->schema([
                        TextEntry::make('progress_date')
                            ->label('Tanggal progres')
                            ->date()
                            ->placeholder('-'),
                        TextEntry::make('rabItem.code')
                            ->label('Item RAB')
                            ->placeholder('-'),
                        TextEntry::make('period_volume')
                            ->label('Volume periode')
                            ->numeric(4),
                        TextEntry::make('status')
                            ->label('Status entry')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('dailyReport.report_date')
                            ->label('Tanggal laporan')
                            ->date()
                            ->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')
                    ->label('Nomor opname')
                    ->searchable()
                    ->sortable(),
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
                TextColumn::make('period_type')
                    ->label('Jenis periode')
                    ->searchable(),
                TextColumn::make('period_start')
                    ->label('Mulai')
                    ->date()
                    ->sortable(),
                TextColumn::make('period_end')
                    ->label('Akhir')
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        OpnamePeriod::STATUS_APPROVED => 'success',
                        OpnamePeriod::STATUS_SUBMITTED => 'warning',
                        OpnamePeriod::STATUS_REJECTED => 'danger',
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
                ViewAction::make(),
                Action::make('submit_approval')
                    ->label('Ajukan persetujuan')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (OpnamePeriod $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && in_array($record->status, [OpnamePeriod::STATUS_DRAFT, OpnamePeriod::STATUS_REJECTED], true)
                            && $user->can('submit', $record)
                            && app(ApprovalRequestPolicy::class)->submit($user, 'opname_period');
                    })
                    ->action(static function (OpnamePeriod $record): void {
                        $actor = auth()->user();

                        // Gerbang policy submit kelompok + gerbang
                        // pengajuan approval umum (subject_key
                        // opname_period); service memeriksa ulang
                        // scope strict terhadap kelompok.
                        if (! $actor instanceof User
                            || ! $actor->can('submit', $record)
                            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'opname_period')) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): mixed => app(OpnamePeriodService::class)
                                ->submitForApproval((int) $record->getKey(), $actor),
                            'Kelompok opname berhasil diajukan untuk persetujuan.',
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
            'index' => ListOpnamePeriods::route('/'),
            'create' => CreateOpnamePeriod::route('/create'),
            'view' => ViewOpnamePeriod::route('/{record}'),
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
                ->title('Data kelompok opname tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(static::domainExceptionTitle($e))
                ->danger()
                ->send();
        }
    }
}
