<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Filament\Resources\Pages\CreateTechnicalSpecification;
use App\Domains\Engineering\Filament\Resources\Pages\EditTechnicalSpecification;
use App\Domains\Engineering\Filament\Resources\Pages\ListTechnicalSpecifications;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\TechnicalSpecificationService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource spesifikasi teknis: model DocumentAttachment yang
 * dibatasi type = `technical_specification`, digerbang
 * DocumentAttachmentPolicy existing (documents.attachments.manage
 * + scope lampiran + gerbang Closed Task 3) — spesifikasi adalah
 * permukaan khusus atas entitas lampiran yang sama, bukan
 * entitas/permission baru.
 *
 * Pembuatan berjalan lewat CreateTechnicalSpecification yang
 * memanggil TechnicalSpecificationService::attachSpecification
 * (storeFile kanonis -> attach Draft revisi berikutnya; service
 * tidak submit/approval). Aksi tabel `submit` adalah transisi
 * Draft -> Submitted milik attachment sendiri lewat
 * DocumentAttachmentService::submit; aksi `replace` membuat
 * revisi baru lalu supersede lewat service spesifikasi. TIDAK
 * ada aksi submit_approval duplikat di resource ini: pengajuan
 * persetujuan spesifikasi mengikuti jalur attachment existing
 * (DocumentAttachmentResource generik + ApprovalService
 * subject_key `document_attachment`), dan tidak ada aksi
 * approve/reject — keputusan akhir hanya ApprovalService (P-17).
 *
 * Daftar mengikuti semantik baca lenient pola attachment:
 * aktor platform tanpa filter; aktor terikat hanya company-nya,
 * dan bila terikat cabang hanya baris branch-nya sendiri atau
 * baris level company (branch null). Jalur tempel strict di
 * service.
 */
class TechnicalSpecificationResource extends Resource
{
    protected static ?string $model = DocumentAttachment::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static ?string $navigationLabel = 'Spesifikasi Teknis';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 9;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $modelLabel = 'Spesifikasi Teknis';

    protected static ?string $pluralModelLabel = 'Spesifikasi Teknis';

    /**
     * @return array<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['title', 'register_number', 'original_name'];
    }

    /**
     * Judul hasil pencarian global: nomor register diutamakan
     * karena title lampiran boleh kosong.
     */
    public static function getGlobalSearchResultTitle(Model $record): string
    {
        if (filled($record->register_number)) {
            return (string) $record->register_number;
        }

        if (filled($record->title)) {
            return (string) $record->title;
        }

        if (filled($record->original_name)) {
            return (string) $record->original_name;
        }

        return static::getModelLabel();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->where('type', 'technical_specification');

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
     * Petakan kode exception domain TechnicalSpecificationService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $messages = [
            'RAB_REVISION_NOT_DRAFT_OR_APPROVED' => 'Spesifikasi hanya dapat ditempel pada item dari revisi RAB Draft atau Approved.',
            'PROJECT_CLOSED' => 'Spesifikasi tidak dapat ditempel pada proyek Closed.',
            'ATTACHMENT_NOT_SUPERSEDABLE' => 'Spesifikasi lama hanya dapat digantikan bila berstatus Submitted atau Approved.',
            'ATTACHMENT_MISMATCH' => 'Lampiran terpilih bukan spesifikasi teknis pada item RAB.',
        ];

        return ValidationException::withMessages([
            'rab_item_id' => [$messages[$e->getMessage()] ?? 'Spesifikasi tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('rab_item_id')
                    ->label('Item RAB')
                    ->options(static function (): array {
                        $actor = auth()->user();

                        // Opsi hanya item dari revisi Draft/Approved
                        // pada proyek yang tidak Closed, ter-scope
                        // perusahaan aktor (baca lenient pola
                        // attachment). Item terarsip tidak muncul
                        // (scope soft-delete model); service tetap
                        // memeriksa ulang semuanya secara strict
                        // sebelum menyimpan file.
                        $query = RabItem::query()
                            ->whereHas('rabRevision', static fn (Builder $query): Builder => $query->whereIn(
                                'status',
                                [RabRevision::STATUS_DRAFT, RabRevision::STATUS_APPROVED],
                            ))
                            ->whereHas('project', static fn (Builder $query): Builder => $query->where('status', '!=', Project::STATUS_CLOSED));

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

                        return $query->orderBy('code')->get()
                            ->mapWithKeys(static fn (RabItem $item): array => [
                                (int) $item->id => $item->code.' - '.$item->name,
                            ])
                            ->all();
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->visibleOn('create')
                    ->helperText('Hanya item dari revisi Draft/Approved pada proyek yang tidak Closed di scope Anda.'),
                FileUpload::make('file')
                    ->label('File spesifikasi teknis')
                    ->disk('s3')
                    ->storeFileNamesIn('file_names')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(20480)
                    ->visibleOn('create')
                    ->required(),
                TextInput::make('issuer')
                    ->label('Issuer')
                    ->nullable()
                    ->maxLength(255),
                TextInput::make('register_number')
                    ->label('Nomor register')
                    ->disabled()
                    ->visibleOn('edit'),
                TextInput::make('revision_number')
                    ->label('Revisi')
                    ->numeric()
                    ->disabled()
                    ->visibleOn('edit'),
                TextInput::make('status')
                    ->label('Status')
                    ->disabled()
                    ->visibleOn('edit')
                    ->helperText('Berubah hanya lewat jalur attachment existing dan keputusan ApprovalService.'),
                DateTimePicker::make('submitted_at')
                    ->disabled()
                    ->visibleOn('edit'),
                DateTimePicker::make('approved_at')
                    ->disabled()
                    ->visibleOn('edit'),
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
                    ->placeholder('-'),
                TextColumn::make('attachable_code')
                    ->label('Item RAB')
                    ->state(static function (DocumentAttachment $record): string {
                        $item = $record->attachable;

                        return $item instanceof RabItem
                            ? $item->code.' - '.$item->name
                            : '-';
                    }),
                TextColumn::make('register_number')
                    ->label('Nomor register')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('revision_number')
                    ->label('Revisi')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        DocumentAttachment::STATUS_APPROVED => 'success',
                        DocumentAttachment::STATUS_SUBMITTED => 'warning',
                        DocumentAttachment::STATUS_REJECTED => 'danger',
                        DocumentAttachment::STATUS_SUPERSEDED => 'gray',
                        default => 'primary',
                    }),
                TextColumn::make('issuer')
                    ->label('Issuer')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('uploadedBy.name')
                    ->label('Diunggah oleh')
                    ->placeholder('-'),
                TextColumn::make('submitted_at')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('approved_at')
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
                // Tidak ada aksi approve/reject/submit_approval di
                // resource ini: pengajuan persetujuan mengikuti
                // jalur attachment existing
                // (DocumentAttachmentResource generik +
                // ApprovalService `document_attachment`), keputusan
                // hanya lewat ApprovalService.
                Action::make('submit')
                    ->label('Submit')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(static function (DocumentAttachment $record): bool {
                        $user = auth()->user();

                        return $record->status === DocumentAttachment::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (DocumentAttachment $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): DocumentAttachment => app(DocumentAttachmentService::class)
                                ->submit((int) $record->getKey(), (int) $actor->getAuthIdentifier()),
                            'Spesifikasi berhasil disubmit.',
                        );
                    }),
                Action::make('replace')
                    ->label('Ganti spesifikasi')
                    ->form([
                        FileUpload::make('file')
                            ->label('File spesifikasi baru')
                            ->disk('s3')
                            ->storeFileNamesIn('file_names')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->maxSize(20480)
                            ->required(),
                        TextInput::make('issuer')
                            ->label('Issuer')
                            ->nullable()
                            ->maxLength(255),
                    ])
                    ->visible(static function (DocumentAttachment $record): bool {
                        $user = auth()->user();

                        return in_array($record->status, [
                            DocumentAttachment::STATUS_SUBMITTED,
                            DocumentAttachment::STATUS_APPROVED,
                        ], true)
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (DocumentAttachment $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runReplace($record, $actor, $data);
                    }),
                EditAction::make()
                    ->visible(static function (DocumentAttachment $record): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('update', $record);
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
            'index' => ListTechnicalSpecifications::route('/'),
            'create' => CreateTechnicalSpecification::route('/create'),
            'edit' => EditTechnicalSpecification::route('/{record}/edit'),
        ];
    }

    /**
     * Jalankan transisi service dan laporkan hasilnya sebagai
     * notifikasi (pola DocumentAttachmentResource::runTransition).
     */
    private static function runTransition(callable $transition, string $successMessage): void
    {
        try {
            $transition();
            Notification::make()
                ->title($successMessage)
                ->success()
                ->send();
        } catch (ValidationException) {
            Notification::make()
                ->title('Spesifikasi tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException|AuthorizationException $e) {
            Notification::make()
                ->title($e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service lampiran.')
                ->danger()
                ->send();
        }
    }

    /**
     * Aksi replace: file baru dari form aksi dilewatkan ke
     * TechnicalSpecificationService::replaceSpecification lewat
     * normalisasi upload yang sama dengan Create page (streaming
     * temp, temp dibersihkan sesudah service selesai — bukan
     * sebelum attach sukses). Metadata tampilan diisi saveQuietly
     * dalam cakupan try yang sama (pola Task 2).
     *
     * @param  array<string, mixed>  $data
     */
    private static function runReplace(DocumentAttachment $record, User $actor, array $data): void
    {
        [$uploadedFile, $localTempPath, $storedTempPath] = static::resolveActionUploadedFile($data);

        $originalName = static::clientOriginalName($data, $uploadedFile->getClientOriginalName());
        $mimeType = $uploadedFile->getMimeType() ?: null;
        $fileSize = $uploadedFile->getSize() !== false ? (int) $uploadedFile->getSize() : null;
        $issuer = isset($data['issuer']) && trim((string) $data['issuer']) !== ''
            ? trim((string) $data['issuer'])
            : null;

        try {
            $replacement = app(TechnicalSpecificationService::class)->replaceSpecification(
                (int) $record->getKey(),
                $uploadedFile,
                $actor,
                $issuer,
            );

            $metadata = array_filter([
                'original_name' => $originalName,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
            ], static fn ($value): bool => $value !== null && $value !== '');

            if ($metadata !== []) {
                $replacement->forceFill($metadata);
                $replacement->saveQuietly();
            }

            Notification::make()
                ->title('Spesifikasi berhasil diganti.')
                ->success()
                ->send();
        } catch (DomainException|AuthorizationException $e) {
            Notification::make()
                ->title($e->getMessage() !== '' ? $e->getMessage() : 'Penggantian spesifikasi ditolak oleh service.')
                ->danger()
                ->send();
        } finally {
            if ($localTempPath !== null && is_file($localTempPath)) {
                unlink($localTempPath);
            }

            if ($storedTempPath !== null) {
                Storage::disk('s3')->delete($storedTempPath);
            }
        }
    }

    /**
     * Normalisasi state FileUpload aksi menjadi UploadedFile.
     * Mengembalikan [file, path temp lokal|null, path temp s3|null];
     * pemanggil wajib membersihkan keduanya di finally.
     *
     * @param  array<string, mixed>  $data
     * @return array{UploadedFile, ?string, ?string}
     */
    private static function resolveActionUploadedFile(array $data): array
    {
        $rawFile = $data['file'] ?? null;

        if (is_array($rawFile)) {
            $rawFile = array_values($rawFile)[0] ?? null;
        }

        if ($rawFile instanceof UploadedFile) {
            return [$rawFile, null, null];
        }

        if (is_string($rawFile) && $rawFile !== '') {
            $disk = Storage::disk('s3');
            static::assertLivewireTempPath($rawFile, 'file');
            $stream = $disk->readStream($rawFile);

            if ($stream === false) {
                throw ValidationException::withMessages([
                    'file' => ['File spesifikasi baru wajib diunggah.'],
                ]);
            }

            $tempPath = tempnam(sys_get_temp_dir(), 'manpro-specification-');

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
            'file' => ['File spesifikasi baru wajib diunggah.'],
        ]);
    }

    /**
     * Nama file client asli dari $data['file_names'] (diisi Filament
     * lewat ->storeFileNamesIn('file_names')). Fallback bila kosong:
     * nama jalur UploadedFile mentah.
     *
     * @param  array<string, mixed>  $data
     */
    private static function clientOriginalName(array $data, ?string $fallback): ?string
    {
        $stored = $data['file_names'] ?? null;

        if (is_array($stored)) {
            $stored = array_values($stored)[0] ?? null;
        }

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return $fallback;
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
