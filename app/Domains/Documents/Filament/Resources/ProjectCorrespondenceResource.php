<?php

namespace App\Domains\Documents\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Filament\Resources\Pages\CreateProjectCorrespondence;
use App\Domains\Documents\Filament\Resources\Pages\ListProjectCorrespondences;
use App\Domains\Documents\Filament\Resources\Pages\ViewProjectCorrespondence;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Documents\Services\ProjectCorrespondenceService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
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
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource register korespondensi: agenda surat masuk/keluar
 * berkait proyek dengan lifecycle Registered -> Archived.
 *
 * Pembuatan berjalan lewat CreateProjectCorrespondence yang
 * memanggil ProjectCorrespondenceService::create (proyek ter-scope
 * tanpa Closed; nomor surat keluar dialokasikan service, nomor
 * surat masuk manual dari form dijaga unique komposit); form tidak
 * pernah menulis model langsung. Aksi tabel `archive` (Registered
 * + can update) memanggil service yang sama, dan halaman view
 * menampilkan lampiran surat dengan aksi `attach_letter` khusus
 * Registered yang juga memanggil service.
 *
 * Tidak ada halaman edit dan tidak ada aksi generik edit/delete:
 * mutasi surat hanya lewat service (arsip + penempelan lampiran).
 * Daftar mengikuti semantik baca lenient entitas baru (pola
 * DocumentTransmittalResource): aktor platform tanpa filter;
 * aktor terikat hanya company-nya, dan bila terikat cabang hanya
 * baris branch-nya sendiri atau baris level company (branch null)
 * — termasuk proyek Closed, yang riwayat suratnya tetap terbaca.
 * Jalur tulis strict di service/policy. ProjectForm: select proyek
 * mengecualikan Closed sejak awal (Task 3); service memeriksa
 * ulang semuanya.
 */
class ProjectCorrespondenceResource extends Resource
{
    protected static ?string $model = ProjectCorrespondence::class;

    protected static string|UnitEnum|null $navigationGroup = 'Dokumen & Korespondensi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'subject';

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
     * Petakan kode exception domain ProjectCorrespondenceService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            default => 'status',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Korespondensi tidak dapat dibuat untuk proyek Closed.',
            'CORRESPONDENCE_NOT_REGISTERED' => 'Lampiran hanya dapat ditambah pada surat berstatus Registered.',
            'CORRESPONDENCE_INVALID_TRANSITION' => 'Transisi status surat tidak valid.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data korespondensi tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
            // Opsi hanya proyek tidak Closed dalam scope lenient
            // aktor (company aktor wajib; aktor terikat cabang
            // hanya proyek cabangnya sendiri atau level company;
            // platform tanpa filter scope). Service tetap memeriksa
            // ulang scope strict + Closed sebelum nomor dialokasikan.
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

        $isIncoming = static fn (Get $get): bool => $get('direction') === ProjectCorrespondence::DIRECTION_INCOMING;
        $isOutgoing = static fn (Get $get): bool => $get('direction') === ProjectCorrespondence::DIRECTION_OUTGOING;

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $projectScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang surat mengikuti proyek.'),
                Select::make('direction')
                    ->label('Arah surat')
                    ->options([
                        ProjectCorrespondence::DIRECTION_INCOMING => 'Surat masuk',
                        ProjectCorrespondence::DIRECTION_OUTGOING => 'Surat keluar',
                    ])
                    ->default(ProjectCorrespondence::DIRECTION_INCOMING)
                    ->live()
                    ->required(),
                DatePicker::make('letter_date')
                    ->label('Tanggal surat')
                    ->required(),
                TextInput::make('subject')
                    ->label('Perihal')
                    ->required()
                    ->maxLength(255),
                TextInput::make('sender_name')
                    ->label('Pengirim')
                    ->visible($isIncoming)
                    ->required($isIncoming)
                    ->maxLength(255),
                TextInput::make('recipient_name')
                    ->label('Penerima')
                    ->visible($isOutgoing)
                    ->required($isOutgoing)
                    ->maxLength(255),
                TextInput::make('number')
                    ->label('Nomor surat')
                    ->visible($isIncoming)
                    ->required($isIncoming)
                    ->maxLength(255)
                    // Ruling C-17: duplikat nomor surat masuk ditolak
                    // sebagai error form field number (rule unik
                    // komposit company+proyek+arah), bukan
                    // QueryException HTTP 500. Jalur service langsung
                    // tetap fail-closed oleh unique DB. Company
                    // efektif diturunkan dari proyek terpilih
                    // (fallback company aktor terikat); tanpa proyek
                    // terpilih rule komposit tidak dipaksakan dan
                    // error required proyek yang berbicara.
                    ->unique(
                        table: 'project_correspondences',
                        column: 'number',
                        modifyRuleUsing: static function (Unique $rule, Get $get): Unique {
                            $projectId = $get('project_id');

                            if ($projectId === null || $projectId === '') {
                                return $rule;
                            }

                            $project = Project::query()
                                ->withoutGlobalScopes()
                                ->find((int) $projectId);

                            $companyId = $project !== null ? (int) $project->company_id : null;

                            if ($companyId === null) {
                                $actor = auth()->user();

                                if ($actor instanceof User && $actor->company_id !== null) {
                                    $companyId = (int) $actor->company_id;
                                }
                            }

                            if ($companyId !== null) {
                                $rule->where('company_id', $companyId);
                            }

                            $rule->where('project_id', (int) $projectId);

                            $direction = $get('direction');

                            if (is_string($direction) && $direction !== '') {
                                $rule->where('direction', $direction);
                            }

                            return $rule;
                        },
                    )
                    ->helperText('Khusus surat masuk: nomor agenda pengirim eksternal apa adanya. Nomor surat keluar dialokasikan sistem dan tidak diisi di sini.'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('number')
                    ->label('Nomor surat'),
                TextEntry::make('direction')
                    ->label('Arah')
                    ->badge()
                    ->color(static fn (string $state): string => $state === ProjectCorrespondence::DIRECTION_INCOMING ? 'warning' : 'primary'),
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('letter_date')
                    ->label('Tanggal surat')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('sender_name')
                    ->label('Pengirim')
                    ->placeholder('-'),
                TextEntry::make('recipient_name')
                    ->label('Penerima')
                    ->placeholder('-'),
                TextEntry::make('subject')
                    ->label('Perihal')
                    ->columnSpanFull(),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => $state === ProjectCorrespondence::STATUS_ARCHIVED ? 'gray' : 'primary'),
                RepeatableEntry::make('attachments')
                    ->label('Lampiran surat')
                    ->schema([
                        TextEntry::make('register_number')
                            ->label('Nomor register')
                            ->placeholder('-'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('issuer')
                            ->label('Pihak surat')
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
                TextColumn::make('number')
                    ->label('Nomor surat')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('direction')
                    ->label('Arah')
                    ->badge()
                    ->color(static fn (string $state): string => $state === ProjectCorrespondence::DIRECTION_INCOMING ? 'warning' : 'primary'),
                TextColumn::make('letter_date')
                    ->label('Tanggal surat')
                    ->date()
                    ->sortable(),
                TextColumn::make('sender_name')
                    ->label('Pengirim')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('recipient_name')
                    ->label('Penerima')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('subject')
                    ->label('Perihal')
                    ->searchable()
                    ->limit(50),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => $state === ProjectCorrespondence::STATUS_ARCHIVED ? 'gray' : 'primary'),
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
                Action::make('archive')
                    ->label('Arsipkan')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->visible(static function (ProjectCorrespondence $record): bool {
                        $user = auth()->user();

                        return $record->status === ProjectCorrespondence::STATUS_REGISTERED
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (ProjectCorrespondence $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): ProjectCorrespondence => app(ProjectCorrespondenceService::class)
                                ->archive((int) $record->getKey(), $actor),
                            'Surat berhasil diarsipkan.',
                        );
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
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
            'index' => ListProjectCorrespondences::route('/'),
            'create' => CreateProjectCorrespondence::route('/create'),
            'view' => ViewProjectCorrespondence::route('/{record}'),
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
                ->title('Data korespondensi tidak valid.')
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
     * ProjectCorrespondenceService; kode tak dikenal tampil apa
     * adanya (pola fallback resource lain).
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; surat tidak dapat diubah.',
            'CORRESPONDENCE_NOT_REGISTERED' => 'Lampiran hanya dapat ditambah pada surat berstatus Registered.',
            'CORRESPONDENCE_INVALID_TRANSITION' => 'Transisi status surat tidak valid.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service korespondensi.',
        };
    }
}
