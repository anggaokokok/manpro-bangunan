<?php

namespace App\Domains\Quality\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\Pages\CreateNonConformance;
use App\Domains\Quality\Filament\Resources\Pages\ListNonConformances;
use App\Domains\Quality\Filament\Resources\Pages\ViewNonConformance;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Services\NonConformanceService;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
 * Resource NCR manual: QC menerbitkan NCR lewat form create (select
 * RabItem, entry/inspeksi/lab sumber opsional, reported_date,
 * description) yang memanggil NonConformanceService::create. Nomor
 * `ncr` tidak pernah ditulis form — dialokasikan service (P-12).
 *
 * TIDAK ADA halaman edit: status HANYA Open/Closed dan penutupan
 * lewat aksi tabel `close` (visible bila Open + can update) dengan
 * form corrective_action/closed_date/closure_notes yang memanggil
 * NonConformanceService::close. Tidak ada pembuatan otomatis dari
 * hasil Rejected/Fail dan tidak ada aksi delete generik.
 *
 * Form select RabItem tanpa trashed pada proyek belum Closed di scope
 * lenient aktor; service tetap memeriksa ulang scope strict + Closed
 * + usability sumber sebelum tulis. Daftar mengikuti semantik baca
 * lenient entitas baru: aktor platform tanpa filter; aktor terikat
 * hanya company-nya, dan bila terikat cabang hanya baris branch-nya
 * sendiri atau baris level company (branch null).
 */
class NonConformanceResource extends Resource
{
    protected static ?string $model = NonConformance::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationCircle;

    protected static ?int $navigationSort = 4;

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
     * Petakan kode exception domain NonConformanceService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola LabTestResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'NONCONFORMANCE_RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            'NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH' => 'progress_entry_id',
            'NONCONFORMANCE_SOURCE_MISMATCH' => 'quality_inspection_id',
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'reported_date',
            default => 'rab_item_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'NCR tidak dapat diterbitkan/ditutup untuk proyek Closed.',
            'NONCONFORMANCE_RAB_ITEM_NOT_USABLE' => 'Item RAB tidak ditemukan atau sudah terarsip.',
            'NONCONFORMANCE_PROGRESS_ENTRY_MISMATCH' => 'Entry progres bukan milik item RAB terpilih.',
            'NONCONFORMANCE_SOURCE_MISMATCH' => 'Sumber inspeksi/lab bukan milik item RAB terpilih.',
            'NONCONFORMANCE_NOT_OPEN' => 'NCR sudah Closed dan tidak dapat ditutup ulang.',
            'PERIOD_CLOSED' => 'Periode tanggal sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal belum terdefinisi; transaksi ditolak.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data NCR tidak valid.'],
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
                    ->options(static fn (): array => self::itemOptions())
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya item tanpa arsip pada proyek yang belum Closed di scope Anda.'),
                Select::make('progress_entry_id')
                    ->label('Entry progres')
                    ->options(static fn (Get $get): array => self::entryOptionsForItem($get('rab_item_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional: kosong berarti NCR berlaku untuk seluruh entry item ini.'),
                Select::make('quality_inspection_id')
                    ->label('Inspeksi sumber')
                    ->options(static fn (Get $get): array => self::inspectionOptionsForItem($get('rab_item_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional: tautan inspeksi QC atas item terpilih.'),
                Select::make('lab_test_id')
                    ->label('Uji lab sumber')
                    ->options(static fn (Get $get): array => self::labOptionsForItem($get('rab_item_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional: tautan uji lab atas item terpilih.'),
                DatePicker::make('reported_date')
                    ->label('Tanggal dilaporkan')
                    ->required()
                    ->helperText('Format Y-m-d; periode tanggal ini diperiksa.'),
                Textarea::make('description')
                    ->label('Deskripsi ketidaksesuaian')
                    ->required()
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('number')
                    ->label('Nomor NCR')
                    ->copyable(),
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
                TextEntry::make('qualityInspection.inspection_date')
                    ->label('Inspeksi sumber')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('labTest.test_date')
                    ->label('Uji lab sumber')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('reported_date')
                    ->label('Tanggal dilaporkan')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        NonConformance::STATUS_CLOSED => 'success',
                        default => 'danger',
                    }),
                TextEntry::make('description')
                    ->label('Deskripsi')
                    ->columnSpanFull(),
                TextEntry::make('corrective_action')
                    ->label('Tindak lanjut koreksi')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('closed_date')
                    ->label('Tanggal tutup')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('closer.name')
                    ->label('Ditutup oleh')
                    ->placeholder('-'),
                TextEntry::make('closed_at')
                    ->label('Ditutup pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('closure_notes')
                    ->label('Catatan penutupan')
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
                TextColumn::make('number')
                    ->label('Nomor NCR')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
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
                TextColumn::make('reported_date')
                    ->label('Tanggal dilaporkan')
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        NonConformance::STATUS_CLOSED => 'success',
                        default => 'danger',
                    }),
                TextColumn::make('closed_date')
                    ->label('Tanggal tutup')
                    ->date()
                    ->sortable()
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
                Action::make('close')
                    ->label('Tutup NCR')
                    ->color('success')
                    ->form([
                        Textarea::make('corrective_action')
                            ->label('Tindak lanjut koreksi')
                            ->required()
                            ->columnSpanFull(),
                        DatePicker::make('closed_date')
                            ->label('Tanggal tutup')
                            ->required()
                            ->helperText('Format Y-m-d; periode tanggal ini diperiksa.'),
                        Textarea::make('closure_notes')
                            ->label('Catatan penutupan')
                            ->nullable()
                            ->columnSpanFull(),
                    ])
                    ->visible(static function (NonConformance $record): bool {
                        $user = auth()->user();

                        return $record->status === NonConformance::STATUS_OPEN
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (NonConformance $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        self::runTransition(
                            static fn (): NonConformance => app(NonConformanceService::class)
                                ->close((int) $record->getKey(), [
                                    'corrective_action' => $data['corrective_action'] ?? null,
                                    'closed_date' => self::normalizeFormDate($data['closed_date'] ?? null),
                                    'closure_notes' => $data['closure_notes'] ?? null,
                                ], $actor),
                            'NCR berhasil ditutup.',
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
            'index' => ListNonConformances::route('/'),
            'create' => CreateNonConformance::route('/create'),
            'view' => ViewNonConformance::route('/{record}'),
        ];
    }

    /**
     * Opsi RabItem untuk scope lenient aktor pada proyek yang belum
     * Closed (tanpa trashed). Service tetap memeriksa ulang usability
     * item + scope strict + Closed sebelum tulis.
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
     * @return array<int, string>
     */
    private static function inspectionOptionsForItem(mixed $rabItemId): array
    {
        if (! is_numeric($rabItemId) || (int) $rabItemId <= 0) {
            return [];
        }

        return QualityInspection::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', (int) $rabItemId)
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(static fn (QualityInspection $inspection): array => [
                (int) $inspection->id => trim((string) $inspection->inspection_type).' — '
                    .($inspection->inspection_date?->format('Y-m-d') ?? '-'),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function labOptionsForItem(mixed $rabItemId): array
    {
        if (! is_numeric($rabItemId) || (int) $rabItemId <= 0) {
            return [];
        }

        return LabTest::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_item_id', (int) $rabItemId)
            ->orderByDesc('test_date')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(static fn (LabTest $labTest): array => [
                (int) $labTest->id => trim((string) $labTest->test_type).' — '
                    .($labTest->test_date?->format('Y-m-d') ?? '-'),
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
                ->title('Data NCR tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(self::domainExceptionTitle($e))
                ->danger()
                ->send();
        }
    }

    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; NCR tidak dapat diubah.',
            'NONCONFORMANCE_NOT_OPEN' => 'NCR sudah Closed dan tidak dapat ditutup ulang.',
            'PERIOD_CLOSED' => 'Periode tanggal sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal belum terdefinisi; transaksi ditolak.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service NCR.',
        };
    }
}
