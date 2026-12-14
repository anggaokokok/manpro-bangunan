<?php

namespace App\Domains\HSE\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\HSE\Filament\Resources\Pages\CreateSafetyInspection;
use App\Domains\HSE\Filament\Resources\Pages\ListSafetyInspections;
use App\Domains\HSE\Filament\Resources\Pages\ViewSafetyInspection;
use App\Domains\HSE\Models\SafetyInspection;
use App\Domains\HSE\Services\SafetyInspectionService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
 * Resource inspeksi K3: form create (proyek mengecualikan
 * Closed, tanggal inspeksi, pemeriksa se-company opsional,
 * lokasi/temuan/catatan tindak lanjut) memanggil
 * SafetyInspectionService::create. TIDAK ADA halaman edit:
 * penyelesaian tindak lanjut lewat aksi tabel
 * `completeFollowUp` (visible bila belum selesai + can update)
 * yang memanggil service yang sama. Status tindak lanjut
 * diturunkan dari `follow_up_completed_at` (belum/sudah +
 * penutupnya) — tanpa kolom status.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau baris
 * level company (branch null). Record proyek Closed tetap
 * terbaca sebagai histori; service tetap memeriksa ulang scope
 * strict + Closed + periode sebelum tulis.
 */
class SafetyInspectionResource extends Resource
{
    protected static ?string $model = SafetyInspection::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static ?int $navigationSort = 5;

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
     * Petakan kode exception domain SafetyInspectionService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola
     * NonConformanceResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'inspection_date',
            'SAFETY_INSPECTION_FOLLOW_UP_ALREADY_COMPLETED' => 'follow_up_notes',
            default => 'project_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Inspeksi K3 tidak dapat dibuat/diselesaikan untuk proyek Closed.',
            'SAFETY_INSPECTION_FOLLOW_UP_ALREADY_COMPLETED' => 'Tindak lanjut inspeksi ini sudah selesai.',
            'PERIOD_CLOSED' => 'Periode tanggal sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal belum terdefinisi; transaksi ditolak.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data inspeksi K3 tidak valid.'],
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
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang inspeksi mengikuti proyek.'),
                DatePicker::make('inspection_date')
                    ->label('Tanggal inspeksi')
                    ->required()
                    ->helperText('Format Y-m-d; periode tanggal ini diperiksa.'),
                Select::make('inspected_by')
                    ->label('Pemeriksa')
                    ->options(static fn (Get $get): array => self::userOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Kosong = Anda sendiri (aktor). Hanya pengguna se-company dengan proyek.'),
                TextInput::make('location')
                    ->label('Lokasi')
                    ->nullable(),
                Textarea::make('findings')
                    ->label('Temuan')
                    ->nullable()
                    ->columnSpanFull(),
                Textarea::make('follow_up_notes')
                    ->label('Catatan tindak lanjut')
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
                TextEntry::make('inspection_date')
                    ->label('Tanggal inspeksi')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('inspector.name')
                    ->label('Pemeriksa')
                    ->placeholder('-'),
                TextEntry::make('location')
                    ->label('Lokasi')
                    ->placeholder('-'),
                TextEntry::make('follow_up_completed_at')
                    ->label('Tindak lanjut')
                    ->badge()
                    ->formatStateUsing(static fn (mixed $state): string => $state !== null ? 'Sudah selesai' : 'Belum selesai')
                    ->color(static fn (mixed $state): string => $state !== null ? 'success' : 'warning'),
                TextEntry::make('followUpCompleter.name')
                    ->label('Diselesaikan oleh')
                    ->placeholder('-'),
                TextEntry::make('findings')
                    ->label('Temuan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('follow_up_notes')
                    ->label('Catatan tindak lanjut')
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
                TextColumn::make('inspection_date')
                    ->label('Tanggal inspeksi')
                    ->date()
                    ->sortable(),
                TextColumn::make('inspector.name')
                    ->label('Pemeriksa')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('location')
                    ->label('Lokasi')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('follow_up_completed_at')
                    ->label('Tindak lanjut')
                    ->badge()
                    ->formatStateUsing(static fn (mixed $state): string => $state !== null ? 'Sudah selesai' : 'Belum selesai')
                    ->color(static fn (mixed $state): string => $state !== null ? 'success' : 'warning'),
                TextColumn::make('followUpCompleter.name')
                    ->label('Diselesaikan oleh')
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
                Action::make('completeFollowUp')
                    ->label('Selesaikan tindak lanjut')
                    ->color('success')
                    ->form([
                        Textarea::make('follow_up_notes')
                            ->label('Catatan tindak lanjut')
                            ->nullable()
                            ->helperText('Kosong mempertahankan catatan tindak lanjut existing.')
                            ->columnSpanFull(),
                    ])
                    ->visible(static function (SafetyInspection $record): bool {
                        $user = auth()->user();

                        return $record->follow_up_completed_at === null
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (SafetyInspection $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        self::runTransition(
                            static fn (): SafetyInspection => app(SafetyInspectionService::class)
                                ->completeFollowUp((int) $record->getKey(), [
                                    'follow_up_notes' => $data['follow_up_notes'] ?? null,
                                ], $actor),
                            'Tindak lanjut inspeksi berhasil diselesaikan.',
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
            'index' => ListSafetyInspections::route('/'),
            'create' => CreateSafetyInspection::route('/create'),
            'view' => ViewSafetyInspection::route('/{record}'),
        ];
    }

    /**
     * Opsi pemeriksa se-company dengan proyek terpilih (tanpa
     * proyek terpilih: company aktor; platform tanpa filter).
     * Service tetap memeriksa ulang se-company proyek sebelum
     * tulis.
     *
     * @return array<int, string>
     */
    private static function userOptionsForProject(mixed $projectId): array
    {
        $project = is_numeric($projectId) && (int) $projectId > 0
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find((int) $projectId)
            : null;
        $actor = auth()->user();

        $companyId = $project !== null
            ? (int) $project->company_id
            : ($actor instanceof User && $actor->company_id !== null ? (int) $actor->company_id : null);

        $query = User::query()
            ->withoutGlobalScopes()
            ->orderBy('name')
            ->orderBy('id');

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        return $query->get()
            ->mapWithKeys(static fn (User $user): array => [
                (int) $user->id => trim((string) $user->name) !== '' ? trim((string) $user->name) : (string) $user->email,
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
                ->title('Data inspeksi K3 tidak valid.')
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
            'PROJECT_CLOSED' => 'Proyek sudah Closed; tindak lanjut tidak dapat diselesaikan.',
            'SAFETY_INSPECTION_FOLLOW_UP_ALREADY_COMPLETED' => 'Tindak lanjut inspeksi ini sudah selesai.',
            'PERIOD_CLOSED' => 'Periode tanggal sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal belum terdefinisi; transaksi ditolak.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service inspeksi K3.',
        };
    }
}
