<?php

namespace App\Domains\Quality\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\Pages\CreateQualityInspection;
use App\Domains\Quality\Filament\Resources\Pages\EditQualityInspection;
use App\Domains\Quality\Filament\Resources\Pages\ListQualityInspections;
use App\Domains\Quality\Filament\Resources\Pages\ViewQualityInspection;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Services\QualityInspectionService;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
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
 * Resource inspeksi mutu QC: pemeriksaan RFI/checklist atas satu
 * RabItem (opsional spesifik satu ProgressEntry), lifecycle
 * Draft -> Recorded. Hasil dicatat lewat aksi tabel
 * `recordResult` (visible bila Draft + can update) yang
 * memanggil QualityInspectionService::recordResult — nilai
 * hasil adalah catatan pemeriksa QC, bukan approval chain.
 *
 * Form create/edit: select RabItem (tanpa trashed, proyek belum
 * Closed, scope lenient aktor; status revisi TIDAK diperiksa),
 * select ProgressEntry milik item terpilih opsional,
 * inspection_type, inspection_date, requested_by opsional
 * (kosong = aktor), notes, dan field berkas berita acara
 * (`signed_minutes`) serta bukti lain (`other`) — keduanya
 * opsional pada Draft; halaman memanggil
 * QualityInspectionService::attachEvidence per berkas terisi
 * sesudah inspeksi tersimpan. Halaman edit hanya untuk Draft.
 * Halaman view menampilkan attachments() per tipe beserta
 * statusnya. Form tidak pernah menulis model langsung.
 *
 * Tidak ada aksi generik delete: koreksi Draft lewat
 * updateDraft. Daftar mengikuti semantik baca lenient entitas
 * baru: aktor platform tanpa filter; aktor terikat hanya
 * company-nya, dan bila terikat cabang hanya baris branch-nya
 * sendiri atau baris level company (branch null). Jalur tulis
 * strict di service/policy.
 */
class QualityInspectionResource extends Resource
{
    protected static ?string $model = QualityInspection::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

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
     * Petakan kode exception domain QualityInspectionService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola resource
     * lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            'QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH' => 'progress_entry_id',
            'QUALITY_INSPECTION_NOT_ATTACHABLE' => 'signed_minutes',
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'inspection_date',
            default => 'rab_item_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Inspeksi mutu tidak dapat dibuat/diubah untuk proyek Closed.',
            'QUALITY_INSPECTION_RAB_ITEM_NOT_USABLE' => 'Item RAB tidak ditemukan atau sudah terarsip.',
            'QUALITY_INSPECTION_PROGRESS_ENTRY_MISMATCH' => 'Entry progres bukan milik item RAB terpilih.',
            'QUALITY_INSPECTION_NOT_DRAFT' => 'Inspeksi hanya dapat diubah selama berstatus Draft.',
            'QUALITY_INSPECTION_NOT_ATTACHABLE' => 'Bukti inspeksi hanya dapat dilampirkan pada inspeksi Draft.',
            'PERIOD_CLOSED' => 'Periode tanggal inspeksi sudah Closed; pencatatan hasil ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal inspeksi belum terdefinisi; pencatatan hasil ditolak.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data inspeksi mutu tidak valid.'],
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
                Select::make('rab_item_id')
                    ->label('Item RAB')
                    ->options(static function (): array {
                        return static::itemOptions();
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya item tanpa arsip pada proyek yang belum Closed di scope Anda. Status revisi tidak diperiksa.'),
                Select::make('progress_entry_id')
                    ->label('Entry progres')
                    ->options(static function (Get $get): array {
                        return static::entryOptionsForItem($get('rab_item_id'));
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional: kosong berarti inspeksi berlaku untuk seluruh entry item ini.'),
                Select::make('inspection_type')
                    ->label('Jenis inspeksi')
                    ->options([
                        QualityInspection::TYPE_RFI => 'RFI',
                        QualityInspection::TYPE_CHECKLIST => 'Checklist',
                    ])
                    ->required()
                    ->default(QualityInspection::TYPE_RFI),
                DatePicker::make('inspection_date')
                    ->label('Tanggal inspeksi')
                    ->required()
                    ->helperText('Format Y-m-d; periode tanggal ini diperiksa saat hasil dicatat.'),
                Select::make('requested_by')
                    ->label('Peminta')
                    ->options(static function (Get $get): array {
                        return static::userOptionsForItem($get('rab_item_id'));
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Kosong = Anda sendiri (aktor). Hanya pengguna se-company dengan proyek item.'),
                Textarea::make('notes')
                    ->label('Catatan / temuan')
                    ->nullable(),
                FileUpload::make('signed_minutes')
                    ->label('Berita acara pemeriksaan')
                    ->disk('s3')
                    ->storeFileNamesIn('signed_minutes_names')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(20480)
                    ->nullable()
                    ->helperText('Opsional pada Draft; menjadi bukti gate Accepted saat hasil dicatat. Hanya PDF/JPEG/PNG/XLS/XLSX, maksimum 20 MB.'),
                FileUpload::make('other')
                    ->label('Checklist / bukti inspeksi')
                    ->disk('s3')
                    ->storeFileNamesIn('other_names')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(20480)
                    ->nullable()
                    ->helperText('Opsional pada Draft; menjadi bukti gate Accepted saat hasil dicatat. Hanya PDF/JPEG/PNG/XLS/XLSX, maksimum 20 MB.'),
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
                TextEntry::make('progressEntry.progress_date')
                    ->label('Tanggal entry progres')
                    ->date()
                    ->placeholder('Umum untuk item'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('inspection_type')
                    ->label('Jenis inspeksi')
                    ->badge()
                    ->placeholder('-'),
                TextEntry::make('inspection_date')
                    ->label('Tanggal inspeksi')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('requester.name')
                    ->label('Peminta')
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        QualityInspection::STATUS_RECORDED => 'success',
                        default => 'primary',
                    }),
                TextEntry::make('result')
                    ->label('Hasil')
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        QualityInspection::RESULT_ACCEPTED => 'success',
                        QualityInspection::RESULT_REJECTED => 'danger',
                        QualityInspection::RESULT_CONDITIONAL => 'warning',
                        default => 'gray',
                    })
                    ->placeholder('-'),
                TextEntry::make('inspector.name')
                    ->label('Pemeriksa')
                    ->placeholder('-'),
                TextEntry::make('inspected_at')
                    ->label('Hasil dicatat pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan / temuan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('attachments')
                    ->label('Berita acara & bukti inspeksi')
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
                TextColumn::make('rabItem.code')
                    ->label('Item RAB')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('inspection_type')
                    ->label('Jenis')
                    ->badge(),
                TextColumn::make('inspection_date')
                    ->label('Tanggal inspeksi')
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        QualityInspection::STATUS_RECORDED => 'success',
                        default => 'primary',
                    }),
                TextColumn::make('result')
                    ->label('Hasil')
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        QualityInspection::RESULT_ACCEPTED => 'success',
                        QualityInspection::RESULT_REJECTED => 'danger',
                        QualityInspection::RESULT_CONDITIONAL => 'warning',
                        default => 'gray',
                    })
                    ->placeholder('-'),
                TextColumn::make('requester.name')
                    ->label('Peminta')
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
                EditAction::make()
                    ->visible(static function (QualityInspection $record): bool {
                        $user = auth()->user();

                        return $record->status === QualityInspection::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    }),
                Action::make('recordResult')
                    ->label('Catat hasil')
                    ->color('success')
                    ->form([
                        Select::make('result')
                            ->label('Hasil')
                            ->options([
                                QualityInspection::RESULT_ACCEPTED => 'Accepted',
                                QualityInspection::RESULT_REJECTED => 'Rejected',
                                QualityInspection::RESULT_CONDITIONAL => 'Conditional',
                            ])
                            ->required(),
                        Select::make('inspected_by')
                            ->label('Pemeriksa')
                            ->options(static fn (QualityInspection $record): array => static::userOptionsForProject((int) $record->project_id))
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Kosong = Anda sendiri (aktor). Hanya pengguna se-company dengan proyek.'),
                        Textarea::make('notes')
                            ->label('Catatan / temuan')
                            ->nullable()
                            ->helperText('Bila terisi, mengganti catatan Draft.'),
                    ])
                    ->visible(static function (QualityInspection $record): bool {
                        $user = auth()->user();

                        return $record->status === QualityInspection::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (QualityInspection $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): QualityInspection => app(QualityInspectionService::class)
                                ->recordResult((int) $record->getKey(), [
                                    'result' => $data['result'] ?? null,
                                    'inspected_by' => $data['inspected_by'] ?? null,
                                    'notes' => $data['notes'] ?? null,
                                ], $actor),
                            'Hasil inspeksi berhasil dicatat.',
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
            'index' => ListQualityInspections::route('/'),
            'create' => CreateQualityInspection::route('/create'),
            'view' => ViewQualityInspection::route('/{record}'),
            'edit' => EditQualityInspection::route('/{record}/edit'),
        ];
    }

    /**
     * Opsi RabItem untuk scope lenient aktor pada proyek yang
     * belum Closed (tanpa trashed). Service tetap memeriksa ulang
     * usability item + scope strict + Closed sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function itemOptions(): array
    {
        $query = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereHas('project', static fn (Builder $query): Builder => $query->where('status', '!=', Project::STATUS_CLOSED))
            ->orderBy('code')
            ->orderBy('id');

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
            ->mapWithKeys(static fn (RabItem $item): array => [
                (int) $item->id => trim((string) $item->code).' — '.trim((string) $item->name),
            ])
            ->all();
    }

    /**
     * Opsi entry progres tanpa trashed milik item terpilih.
     * Service tetap memeriksa ulang mismatch sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function entryOptionsForItem(mixed $rabItemId): array
    {
        if (! is_numeric($rabItemId) || (int) $rabItemId <= 0) {
            return [];
        }

        return ProgressEntry::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', (int) $rabItemId)
            ->orderByDesc('progress_date')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(static function (ProgressEntry $entry): array {
                $label = $entry->progress_date !== null ? $entry->progress_date->format('Y-m-d') : '-';

                return [(int) $entry->id => $label.' — '.trim((string) $entry->period_volume)];
            })
            ->all();
    }

    /**
     * Opsi peminta untuk item terpilih form: pengguna se-company
     * dengan proyek item (fallback company aktor).
     *
     * @return array<int, string>
     */
    private static function userOptionsForItem(mixed $rabItemId): array
    {
        $projectId = null;

        if (is_numeric($rabItemId) && (int) $rabItemId > 0) {
            $item = RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find((int) $rabItemId);
            $projectId = $item !== null ? (int) $item->project_id : null;
        }

        return static::userOptionsForProject($projectId);
    }

    /**
     * Opsi pengguna tertugaskan se-company dengan proyek
     * terpilih (tanpa proyek terpilih: company aktor; platform
     * tanpa filter). Service tetap memeriksa ulang se-company
     * proyek sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function userOptionsForProject(?int $projectId): array
    {
        $query = User::query()
            ->withoutGlobalScopes()
            ->orderBy('name')
            ->orderBy('id');

        $project = $projectId !== null
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($projectId)
            : null;
        $actor = auth()->user();

        $companyId = $project !== null
            ? (int) $project->company_id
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
                ->title('Data inspeksi mutu tidak valid.')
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
     * QualityInspectionService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; inspeksi tidak dapat diubah.',
            'QUALITY_INSPECTION_NOT_DRAFT' => 'Hasil inspeksi hanya dapat dicatat selama berstatus Draft.',
            'PERIOD_CLOSED' => 'Periode tanggal inspeksi sudah Closed; pencatatan hasil ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal inspeksi belum terdefinisi; pencatatan hasil ditolak.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service inspeksi mutu.',
        };
    }
}
