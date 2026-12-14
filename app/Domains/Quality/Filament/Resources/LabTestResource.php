<?php

namespace App\Domains\Quality\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\Pages\CreateLabTest;
use App\Domains\Quality\Filament\Resources\Pages\EditLabTest;
use App\Domains\Quality\Filament\Resources\Pages\ListLabTests;
use App\Domains\Quality\Filament\Resources\Pages\ViewLabTest;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Services\LabTestService;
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
use Filament\Forms\Components\TextInput;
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
 * Resource uji lab kondisional per RabItem: sampel dicatat pada
 * Draft (tanpa membaca flag requires_lab_test — gate Task 4 yang
 * membaca flag), hasil Pass/Fail beserta nilai/satuan DICATAT aktor
 * lewat aksi tabel `recordResult` (visible bila Draft + can update)
 * yang memanggil LabTestService::recordResult. TIDAK ADA ambang
 * otomatis dan tidak ada approval chain: hasil adalah catatan
 * laboran/QC apa adanya.
 *
 * Form create/edit: select RabItem (tanpa trashed, proyek belum
 * Closed, scope lenient aktor; status revisi TIDAK diperiksa),
 * select ProgressEntry milik item terpilih opsional, test_type
 * (Concrete/Soil/Asphalt/Aggregate), sample_date, notes, dan field
 * berkas hasil lab (`lab_result`) opsional pada Draft; halaman
 * memanggil LabTestService::attachResult per berkas terisi sesudah
 * uji tersimpan. Halaman edit hanya untuk Draft. Halaman view
 * menampilkan attachments() bertipe lab_result beserta statusnya.
 * Form tidak pernah menulis model langsung.
 *
 * Sertifikat material Procurement Tahap 4 (`material_certificate`
 * pada MaterialApproval) adalah entitas/gate BERBEDA dan tidak
 * muncul di resource ini. `external_certificate_number` adalah
 * nomor lab eksternal teks bebas, bukan nomor sistem.
 *
 * Tidak ada aksi generik delete: koreksi Draft lewat updateDraft.
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan bila
 * terikat cabang hanya baris branch-nya sendiri atau baris level
 * company (branch null). Jalur tulis strict di service/policy.
 */
class LabTestResource extends Resource
{
    protected static ?string $model = LabTest::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 3;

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
     * Petakan kode exception domain LabTestService menjadi error
     * field form agar kegagalan bisnis tampil sebagai validation
     * error, bukan HTTP 500 (pola QualityInspectionResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'LAB_TEST_RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            'LAB_TEST_PROGRESS_ENTRY_MISMATCH' => 'progress_entry_id',
            'LAB_TEST_NOT_ATTACHABLE' => 'lab_result',
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'test_date',
            default => 'rab_item_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Uji lab tidak dapat dibuat/diubah untuk proyek Closed.',
            'LAB_TEST_RAB_ITEM_NOT_USABLE' => 'Item RAB tidak ditemukan atau sudah terarsip.',
            'LAB_TEST_PROGRESS_ENTRY_MISMATCH' => 'Entry progres bukan milik item RAB terpilih.',
            'LAB_TEST_NOT_DRAFT' => 'Uji lab hanya dapat diubah selama berstatus Draft.',
            'LAB_TEST_NOT_ATTACHABLE' => 'Hasil lab hanya dapat dilampirkan pada uji Draft.',
            'PERIOD_CLOSED' => 'Periode tanggal uji sudah Closed; pencatatan hasil ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal uji belum terdefinisi; pencatatan hasil ditolak.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data uji lab tidak valid.'],
        ]);
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat menyajikan
     * string Y-m-d maupun instance DateTime) menjadi string Y-m-d
     * untuk service; kosong menjadi null.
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
                    ->helperText('Hanya item tanpa arsip pada proyek yang belum Closed di scope Anda. Flag lab tidak dibaca saat sampel dicatat.'),
                Select::make('progress_entry_id')
                    ->label('Entry progres')
                    ->options(static function (Get $get): array {
                        return static::entryOptionsForItem($get('rab_item_id'));
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional: kosong berarti uji berlaku untuk seluruh entry item ini.'),
                Select::make('test_type')
                    ->label('Jenis uji')
                    ->options([
                        LabTest::TYPE_CONCRETE => 'Beton (kuat tekan)',
                        LabTest::TYPE_SOIL => 'Tanah (compaction/CBR)',
                        LabTest::TYPE_ASPHALT => 'Aspal',
                        LabTest::TYPE_AGGREGATE => 'Agregat',
                    ])
                    ->required()
                    ->default(LabTest::TYPE_CONCRETE),
                DatePicker::make('sample_date')
                    ->label('Tanggal sampel')
                    ->required()
                    ->helperText('Format Y-m-d; tanggal uji tidak boleh sebelum tanggal sampel.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable(),
                FileUpload::make('lab_result')
                    ->label('Hasil lab')
                    ->disk('s3')
                    ->storeFileNamesIn('lab_result_names')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(20480)
                    ->nullable()
                    ->helperText('Opsional pada Draft; menjadi bukti gate Pass saat hasil dicatat. Hanya PDF/JPEG/PNG/XLS/XLSX, maksimum 20 MB.'),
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
                TextEntry::make('test_type')
                    ->label('Jenis uji')
                    ->badge()
                    ->placeholder('-'),
                TextEntry::make('sample_date')
                    ->label('Tanggal sampel')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        LabTest::STATUS_RECORDED => 'success',
                        default => 'primary',
                    }),
                TextEntry::make('result_status')
                    ->label('Hasil')
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        LabTest::RESULT_PASS => 'success',
                        LabTest::RESULT_FAIL => 'danger',
                        default => 'gray',
                    })
                    ->placeholder('-'),
                TextEntry::make('result_value')
                    ->label('Nilai hasil')
                    ->placeholder('-'),
                TextEntry::make('result_unit')
                    ->label('Satuan')
                    ->placeholder('-'),
                TextEntry::make('test_date')
                    ->label('Tanggal uji')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('tester.name')
                    ->label('Teknisi')
                    ->placeholder('-'),
                TextEntry::make('tested_at')
                    ->label('Hasil dicatat pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('external_certificate_number')
                    ->label('Nomor lab eksternal')
                    ->helperText('Teks bebas, bukan nomor sistem.')
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('attachments')
                    ->label('Bukti hasil lab')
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
                TextColumn::make('test_type')
                    ->label('Jenis uji')
                    ->badge(),
                TextColumn::make('sample_date')
                    ->label('Tanggal sampel')
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        LabTest::STATUS_RECORDED => 'success',
                        default => 'primary',
                    }),
                TextColumn::make('result_status')
                    ->label('Hasil')
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        LabTest::RESULT_PASS => 'success',
                        LabTest::RESULT_FAIL => 'danger',
                        default => 'gray',
                    })
                    ->placeholder('-'),
                TextColumn::make('tester.name')
                    ->label('Teknisi')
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
                    ->visible(static function (LabTest $record): bool {
                        $user = auth()->user();

                        return $record->status === LabTest::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    }),
                Action::make('recordResult')
                    ->label('Catat hasil')
                    ->color('success')
                    ->form([
                        DatePicker::make('test_date')
                            ->label('Tanggal uji')
                            ->required()
                            ->helperText('Format Y-m-d, tidak boleh sebelum tanggal sampel; periode tanggal ini diperiksa.'),
                        TextInput::make('result_value')
                            ->label('Nilai hasil')
                            ->helperText('Angka desimal polos, maksimal 4 digit desimal — tanpa tanda/eksponen. Boleh kosong.'),
                        TextInput::make('result_unit')
                            ->label('Satuan')
                            ->required()
                            ->helperText('Mis. MPa, %, CBR.'),
                        Select::make('result_status')
                            ->label('Hasil')
                            ->options([
                                LabTest::RESULT_PASS => 'Pass',
                                LabTest::RESULT_FAIL => 'Fail',
                            ])
                            ->required()
                            ->helperText('Nilai DICATAT aktor — tidak ada ambang otomatis.'),
                        Select::make('tested_by')
                            ->label('Teknisi')
                            ->options(static fn (LabTest $record): array => static::userOptionsForProject((int) $record->project_id))
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->helperText('Kosong = Anda sendiri (aktor). Hanya pengguna se-company dengan proyek.'),
                        TextInput::make('external_certificate_number')
                            ->label('Nomor lab eksternal')
                            ->helperText('Teks bebas, bukan nomor sistem.'),
                        Textarea::make('notes')
                            ->label('Catatan')
                            ->nullable()
                            ->helperText('Bila terisi, mengganti catatan Draft.'),
                    ])
                    ->visible(static function (LabTest $record): bool {
                        $user = auth()->user();

                        return $record->status === LabTest::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (LabTest $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): LabTest => app(LabTestService::class)
                                ->recordResult((int) $record->getKey(), [
                                    'test_date' => LabTestResource::normalizeFormDate($data['test_date'] ?? null),
                                    'result_value' => $data['result_value'] ?? null,
                                    'result_unit' => $data['result_unit'] ?? null,
                                    'result_status' => $data['result_status'] ?? null,
                                    'tested_by' => $data['tested_by'] ?? null,
                                    'external_certificate_number' => $data['external_certificate_number'] ?? null,
                                    'notes' => $data['notes'] ?? null,
                                ], $actor),
                            'Hasil uji lab berhasil dicatat.',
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
            'index' => ListLabTests::route('/'),
            'create' => CreateLabTest::route('/create'),
            'view' => ViewLabTest::route('/{record}'),
            'edit' => EditLabTest::route('/{record}/edit'),
        ];
    }

    /**
     * Opsi RabItem untuk scope lenient aktor pada proyek yang
     * belum Closed (tanpa trashed). Service tetap memeriksa ulang
     * usability item + scope strict + Closed sebelum tulis; flag
     * requires_lab_test tidak dipakai sebagai filter (sampel untuk
     * item tak berflag sah dicatat).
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
     * Opsi teknisi se-company dengan proyek terpilih (tanpa proyek
     * terpilih: company aktor; platform tanpa filter). Service tetap
     * memeriksa ulang se-company proyek sebelum tulis.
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
                ->title('Data uji lab tidak valid.')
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
     * LabTestService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; uji lab tidak dapat diubah.',
            'LAB_TEST_NOT_DRAFT' => 'Hasil uji lab hanya dapat dicatat selama berstatus Draft.',
            'PERIOD_CLOSED' => 'Periode tanggal uji sudah Closed; pencatatan hasil ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal uji belum terdefinisi; pencatatan hasil ditolak.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service uji lab.',
        };
    }
}
