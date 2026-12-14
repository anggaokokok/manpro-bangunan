<?php

namespace App\Domains\Contract\Filament\Resources;

use App\Domains\Contract\Filament\Resources\Pages\CreateProject;
use App\Domains\Contract\Filament\Resources\Pages\EditProject;
use App\Domains\Contract\Filament\Resources\Pages\ListProjects;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Contract\Services\ProjectHandoverService;
use App\Domains\Contract\Services\ProjectService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Support\CompanyScopedUniqueRule;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource proyek: CRUD digerbang permission contract.projects.*
 * lewat ProjectPolicy; pembuatan/pengubahan berjalan lewat
 * ProjectService sebagai satu-satunya pembuat/pengubah (pola
 * CreateDocumentAttachment/CreateMaterial), transisi status hanya
 * lewat aksi activate/close yang memanggil service yang sama, dan
 * serah terima/as-built/tutup final (Task 7 Tahap 8) lewat aksi
 * catat_pho/catat_fho/unggah_asbuilt/tutup_final yang memanggil
 * ProjectHandoverService (tutup final tetap lewat
 * ProjectService::close di dalam service itu).
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola DocumentAttachmentResource): aktor platform tanpa filter
 * company/branch; aktor terikat hanya company-nya, dan bila terikat
 * cabang hanya baris branch-nya sendiri atau baris level company
 * (branch null). Model Project tidak memakai BranchScope strict.
 * Aksi hapus Filament memicu soft-delete (arsip); unique kode
 * per company tetap permanen termasuk baris terarsip.
 */
class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;

    protected static string|UnitEnum|null $navigationGroup = 'Proyek & Kontrak';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static ?int $navigationSort = 1;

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
     * Paksa scope mengikuti aktor terikat, apa pun isi form yang
     * disubmit (field terikat disabled tidak ikut dehidrasi): company
     * selalu company aktor, branch selalu branch aktor bila aktor
     * terikat cabang. Mencegah baris berpindah company/cabang lewat
     * create/edit (pola resource master).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forceScopeForBoundActor(array $data, User $actor): array
    {
        if ($actor->company_id !== null) {
            $data['company_id'] = (int) $actor->company_id;
        }

        if ($actor->branch_id !== null) {
            $data['branch_id'] = (int) $actor->branch_id;
        }

        return $data;
    }

    public static function form(Schema $schema): Schema
    {
        $actor = auth()->user();
        $isBoundActor = $actor instanceof User && $actor->company_id !== null;
        $isBranchBoundActor = $actor instanceof User && $actor->branch_id !== null;

        $companySelect = Select::make('company_id')
            ->relationship('company', 'name', function (Builder $query): Builder {
                $actor = auth()->user();

                if ($actor instanceof User && $actor->company_id !== null) {
                    $query->whereKey((int) $actor->company_id);
                }

                return $query;
            })
            ->searchable()
            ->preload();

        if ($isBoundActor) {
            $companySelect
                ->default((int) $actor->company_id)
                ->disabled()
                ->helperText('Otomatis mengikuti company Anda.');
        } else {
            $companySelect->required();
        }

        $branchSelect = Select::make('branch_id')
            ->relationship('branch', 'code', function (Builder $query): Builder {
                $actor = auth()->user();

                if ($actor instanceof User && $actor->company_id !== null) {
                    $query->where('company_id', (int) $actor->company_id);

                    if ($actor->branch_id !== null) {
                        $query->whereKey((int) $actor->branch_id);
                    }
                }

                return $query;
            })
            ->nullable()
            ->helperText('Kosong = level company (semua cabang).')
            ->searchable()
            ->preload();

        if ($isBranchBoundActor) {
            $branchSelect
                ->default((int) $actor->branch_id)
                ->disabled()
                ->helperText('Otomatis mengikuti cabang Anda.');
        }

        $clientScopeLookup = static function (Builder $query): Builder {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);
            }

            return $query;
        };

        $projectManagerScopeLookup = static function (Builder $query): Builder {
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

        return $schema
            ->components([
                $companySelect,
                $branchSelect,
                TextInput::make('code')
                    ->required()
                    ->maxLength(255)
                    ->unique(table: 'projects', column: 'code', ignoreRecord: true, modifyRuleUsing: CompanyScopedUniqueRule::usingCompanyScope()),
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Select::make('client_id')
                    ->label('Klien')
                    ->relationship('client', 'name', $clientScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                Select::make('project_manager_id')
                    ->label('Project Manager')
                    ->relationship('projectManager', 'name', $projectManagerScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload(),
                TextInput::make('estimated_value')
                    ->label('Nilai estimasi awal')
                    ->numeric()
                    ->nullable(),
                TextInput::make('currency_code')
                    ->label('Kode mata uang')
                    ->default(static fn (): string => app(CurrencyService::class)->defaultCurrency())
                    ->required()
                    ->maxLength(255),
                DatePicker::make('start_date')
                    ->label('Tanggal mulai')
                    ->nullable(),
                DatePicker::make('end_date')
                    ->label('Tanggal selesai')
                    ->nullable()
                    ->afterOrEqual('start_date'),
                Select::make('status')
                    ->label('Status')
                    ->options([
                        Project::STATUS_DRAFT => Project::STATUS_DRAFT,
                        Project::STATUS_ACTIVE => Project::STATUS_ACTIVE,
                        Project::STATUS_CLOSED => Project::STATUS_CLOSED,
                    ])
                    ->default(Project::STATUS_DRAFT)
                    ->visibleOn('create')
                    ->required()
                    ->helperText('Transisi status sesudah pembuatan lewat aksi Aktifkan/Tutup pada daftar.'),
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
                TextColumn::make('code')
                    ->searchable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('client.name')
                    ->label('Klien')
                    ->searchable(),
                TextColumn::make('projectManager.name')
                    ->label('Project Manager')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Project::STATUS_ACTIVE => 'success',
                        Project::STATUS_CLOSED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('estimated_value')
                    ->label('Estimasi awal')
                    ->numeric(2)
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('start_date')
                    ->date()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('end_date')
                    ->date()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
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
                Action::make('activate')
                    ->label('Aktifkan')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $record->status === Project::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Project $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Project => app(ProjectService::class)
                                ->activate((int) $record->getKey(), $actor),
                            'Proyek berhasil diaktifkan.',
                        );
                    }),
                Action::make('close')
                    ->label('Tutup')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        // Tutup generik hanya untuk proyek Draft atau
                        // proyek Active yang sudah ber-FHO; proyek
                        // Active tanpa FHO ditutup lewat tutup_final
                        // sesudah seluruh prasyarat penutupan lolos.
                        // ProjectService::close untuk proyek Active
                        // juga menegakkan prasyarat final yang sama
                        // (ruling Task 8), jadi visibilitas ini bukan
                        // satu-satunya gerbang.
                        return ($record->status === Project::STATUS_DRAFT
                            || ($record->status === Project::STATUS_ACTIVE
                                && static::hasHandoverType($record, ProjectHandover::TYPE_FHO)))
                            && $user instanceof User
                            && $user->can('close', $record);
                    })
                    ->action(static function (Project $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('close', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Project => app(ProjectService::class)
                                ->close((int) $record->getKey(), $actor),
                            'Proyek berhasil ditutup.',
                        );
                    }),
                Action::make('catat_pho')
                    ->label('Catat PHO')
                    ->color('success')
                    ->form([
                        DatePicker::make('handover_date')
                            ->label('Tanggal PHO')
                            ->required(),
                        FileUpload::make('file')
                            ->label('Berita acara serah terima sementara')
                            ->disk('s3')
                            ->storeFileNamesIn('file_names')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->maxSize(20480)
                            ->required(),
                        Textarea::make('notes')
                            ->label('Catatan')
                            ->nullable(),
                    ])
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $record->status === Project::STATUS_ACTIVE
                            && ! static::hasHandoverType($record, ProjectHandover::TYPE_PHO)
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Project $record, array $data): void {
                        static::runRecordHandover(ProjectHandover::TYPE_PHO, $record, $data);
                    }),
                Action::make('catat_fho')
                    ->label('Catat FHO')
                    ->color('success')
                    ->form([
                        DatePicker::make('handover_date')
                            ->label('Tanggal FHO')
                            ->required(),
                        FileUpload::make('file')
                            ->label('Berita acara serah terima akhir')
                            ->disk('s3')
                            ->storeFileNamesIn('file_names')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->maxSize(20480)
                            ->required(),
                        Textarea::make('notes')
                            ->label('Catatan')
                            ->nullable(),
                    ])
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $record->status === Project::STATUS_ACTIVE
                            && static::hasHandoverType($record, ProjectHandover::TYPE_PHO)
                            && ! static::hasHandoverType($record, ProjectHandover::TYPE_FHO)
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Project $record, array $data): void {
                        static::runRecordHandover(ProjectHandover::TYPE_FHO, $record, $data);
                    }),
                Action::make('unggah_asbuilt')
                    ->label('Unggah as-built')
                    ->form([
                        TextInput::make('title')
                            ->label('Judul berkas as-built')
                            ->required()
                            ->maxLength(255),
                        FileUpload::make('file')
                            ->label('Berkas as-built')
                            ->disk('s3')
                            ->storeFileNamesIn('file_names')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->maxSize(20480)
                            ->required(),
                    ])
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $record->status === Project::STATUS_ACTIVE
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Project $record, array $data): void {
                        static::runAttachAsBuilt($record, $data);
                    }),
                Action::make('tutup_final')
                    ->label('Tutup final')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $record->status === Project::STATUS_ACTIVE
                            && static::hasHandoverType($record, ProjectHandover::TYPE_FHO)
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (Project $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): Project => app(ProjectHandoverService::class)
                                ->finalClose((int) $record->getKey(), $actor),
                            'Proyek berhasil ditutup secara final.',
                        );
                    }),
                EditAction::make()
                    ->visible(static function (Project $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('update', $record);
                    }),
                DeleteAction::make()
                    ->visible(static function (Project $record): bool {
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
            'index' => ListProjects::route('/'),
            'create' => CreateProject::route('/create'),
            'edit' => EditProject::route('/{record}/edit'),
        ];
    }

    /**
     * Proyek sudah memiliki catatan serah terima bertipe itu
     * (tidak terarsip) — dipakai gerbang visible aksi penutupan.
     */
    private static function hasHandoverType(Project $record, string $type): bool
    {
        return ProjectHandover::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $record->getKey())
            ->where('type', $type)
            ->exists();
    }

    /**
     * Catat PHO/FHO dari aksi tabel: delegasikan ke
     * ProjectHandoverService; gerbang UI policy diperiksa ulang di
     * handler. File form aksi dinormalisasi menjadi UploadedFile
     * pola ViewInvoice (streaming temp, dibersihkan di finally).
     *
     * @param  array<string, mixed>  $data
     */
    private static function runRecordHandover(string $type, Project $record, array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('update', $record)) {
            abort(403);
        }

        [$uploadedFile, $localTempPath, $storedTempPath] = static::resolveUploadedFile($data);

        try {
            $service = app(ProjectHandoverService::class);
            $date = static::normalizeFormDate($data['handover_date'] ?? null);
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null;

            if ($type === ProjectHandover::TYPE_PHO) {
                $service->recordPho((int) $record->getKey(), (string) $date, $uploadedFile, $actor, $notes);
                $title = 'Serah terima sementara (PHO) berhasil dicatat.';
            } else {
                $service->recordFho((int) $record->getKey(), (string) $date, $uploadedFile, $actor, $notes);
                $title = 'Serah terima akhir (FHO) berhasil dicatat.';
            }

            Notification::make()
                ->title($title)
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data serah terima tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Proyek tidak ditemukan.')
                ->danger()
                ->send();
        } finally {
            static::cleanupResolvedFile($localTempPath, $storedTempPath);
        }
    }

    /**
     * Unggah as-built dari aksi tabel: delegasikan ke
     * ProjectHandoverService::attachAsBuilt dengan pola file yang
     * sama seperti runRecordHandover.
     *
     * @param  array<string, mixed>  $data
     */
    private static function runAttachAsBuilt(Project $record, array $data): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('update', $record)) {
            abort(403);
        }

        [$uploadedFile, $localTempPath, $storedTempPath] = static::resolveUploadedFile($data);

        try {
            app(ProjectHandoverService::class)->attachAsBuilt(
                (int) $record->getKey(),
                $uploadedFile,
                (string) ($data['title'] ?? ''),
                $actor,
            );

            Notification::make()
                ->title('Berkas as-built berhasil diunggah.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data as-built tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Proyek tidak ditemukan.')
                ->danger()
                ->send();
        } finally {
            static::cleanupResolvedFile($localTempPath, $storedTempPath);
        }
    }

    /**
     * Normalisasi state FileUpload aksi menjadi UploadedFile
     * (pola ViewInvoice::resolveUploadedFile): file string pada
     * disk s3 distreaming ke temp lokal. Pemanggil wajib
     * membersihkan keduanya lewat cleanupResolvedFile di finally.
     *
     * @param  array<string, mixed>  $data
     * @return array{UploadedFile, ?string, ?string}
     */
    private static function resolveUploadedFile(array $data): array
    {
        $rawFile = $data['file'] ?? null;

        if (is_array($rawFile)) {
            $rawFile = array_values($rawFile)[0] ?? null;
        }

        if ($rawFile instanceof UploadedFile) {
            return [$rawFile, null, null];
        }

        if (is_string($rawFile) && $rawFile !== '') {
            static::assertLivewireTempPath($rawFile, 'file');
            $stream = Storage::disk('s3')->readStream($rawFile);

            if ($stream === false) {
                throw ValidationException::withMessages([
                    'file' => ['File wajib diunggah.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-handover-');

            if ($tempPath === false) {
                fclose($stream);

                throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
            }

            try {
                $target = fopen($tempPath, 'wb');

                if ($target === false) {
                    throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
                }

                try {
                    if (stream_copy_to_stream($stream, $target) === false) {
                        throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
                    }
                } finally {
                    fclose($target);
                }
            } catch (\Throwable $e) {
                fclose($stream);
                unlink($tempPath);

                throw $e;
            }

            fclose($stream);

            return [
                new UploadedFile($tempPath, basename($rawFile), null, 0, true),
                $tempPath,
                $rawFile,
            ];
        }

        throw ValidationException::withMessages([
            'file' => ['File wajib diunggah.'],
        ]);
    }

    private static function cleanupResolvedFile(?string $localTempPath, ?string $storedTempPath): void
    {
        if ($localTempPath !== null && is_file($localTempPath)) {
            unlink($localTempPath);
        }

        if ($storedTempPath !== null) {
            Storage::disk('s3')->delete($storedTempPath);
        }
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat menyajikan
     * string Y-m-d maupun instance DateTime) menjadi string Y-m-d;
     * kosong menjadi null (pola ContractResource).
     */
    private static function normalizeFormDate(mixed $value): ?string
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
                ->title('Data proyek tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Guard prefix temp Livewire (Task 10): path dari state
     * FileUpload hanya boleh menunjuk objek temp (di bawah
     * prefix temp Livewire atau nama polos temp Filament di
     * root disk); path bersarang di luar prefix ditolak tanpa
     * dibaca lewat readStream maupun dihapus lewat delete.
     *
     * @throws ValidationException
     */
    private static function assertLivewireTempPath(string $path, string $field): void
    {
        $prefix = rtrim((string) (config('livewire.temporary_file_upload.directory', 'livewire-tmp') ?: 'livewire-tmp'), '/').'/';
        // Bentuk sah path temp: di bawah prefix temp Livewire,
        // atau nama file polos hasil simpanan FileUpload Filament
        // di root disk (tanpa direktori — dibuktikan suite
        // existing). Path bersarang lain (mis. kunci kanonis
        // documents/...) selalu ditolak.
        $isBareTempName = $path !== '' && ! str_contains($path, '/') && ! str_contains($path, '\\');

        if (! str_starts_with($path, $prefix) && ! $isBareTempName) {
            throw ValidationException::withMessages([
                $field => ['File upload harus berupa file temp yang valid.'],
            ]);
        }
    }
}
