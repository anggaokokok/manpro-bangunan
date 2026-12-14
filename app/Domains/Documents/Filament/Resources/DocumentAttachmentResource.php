<?php

namespace App\Domains\Documents\Filament\Resources;

use App\Domains\Documents\Filament\Resources\Pages\CreateDocumentAttachment;
use App\Domains\Documents\Filament\Resources\Pages\EditDocumentAttachment;
use App\Domains\Documents\Filament\Resources\Pages\ListDocumentAttachments;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use App\Domains\Platform\Approvals\Services\ApprovalService;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource bukti lampiran.
 *
 * Pembuatan berjalan lewat CreateDocumentAttachment::handleRecordCreation
 * yang memanggil DocumentAttachmentService (storeFile lalu attach)
 * sebagai satu-satunya pembuat; field-field sistem (status, nomor
 * register, revisi, penanda submit/approve, supersedes) tidak dapat
 * diubah dari form edit — transisi status hanya lewat service.
 *
 * Keputusan akhir lampiran (ruling P-17, Task 8): tidak ada aksi
 * Approve/Reject langsung di resource ini. Aksi "Ajukan persetujuan"
 * hanya mengajukan ApprovalService::submit (dengan gerbang
 * ApprovalRequestPolicy::submit dipanggil eksplisit); keputusan
 * Approve/Reject hanya dari inbox ApprovalRequestResource lewat
 * ApprovalService, dan hanya jalur itulah yang boleh memanggil
 * DocumentAttachmentService::markApproved/reject sebagai transisi
 * final.
 */
class DocumentAttachmentResource extends Resource
{
    protected static ?string $model = DocumentAttachment::class;

    protected static string|UnitEnum|null $navigationGroup = 'Dokumen & Korespondensi';

    protected static ?string $navigationLabel = 'Bukti Lampiran';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocument;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $modelLabel = 'Bukti Lampiran';

    protected static ?string $pluralModelLabel = 'Bukti Lampiran';

    /**
     * Daftar mengikuti predikat scope policy yang sama: aktor
     * terikat hanya baris company-nya (branch null = level company,
     * terlihat seluruh company; branch terikat lain hanya branch sama).
     */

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
     * disubmit (field terikat disabled tidak ikut dehidrasi).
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
            ->helperText('Kosong = lampiran level company.')
            ->searchable()
            ->preload();

        if ($isBranchBoundActor) {
            $branchSelect
                ->default((int) $actor->branch_id)
                ->disabled()
                ->helperText('Otomatis mengikuti cabang Anda.');
        }

        // Scope (company/branch) dan identitas bukti (attachable/type)
        // tidak diubah dari form edit: mengubahnya akan memindahkan
        // bukti lintas scope atau merusak pasangan revisi/gate.
        $companySelect->disabledOn('edit');
        $branchSelect->disabledOn('edit');

        $typeOptions = array_combine(DocumentAttachment::TYPES, DocumentAttachment::TYPES);

        return $schema
            ->components([
                $companySelect,
                $branchSelect,
                Select::make('attachable_type')
                    ->label('Attachable type')
                    ->options([Company::class => 'Company'])
                    ->default(Company::class)
                    ->required()
                    ->disabledOn('edit'),
                TextInput::make('attachable_id')
                    ->label('Attachable ID')
                    ->numeric()
                    ->required()
                    ->disabledOn('edit'),
                Select::make('type')
                    ->label('Jenis bukti')
                    ->options($typeOptions)
                    ->required()
                    ->disabledOn('edit'),
                TextInput::make('title')
                    ->nullable()
                    ->maxLength(255),
                FileUpload::make('file')
                    ->label('File bukti')
                    ->disk('s3')
                    ->storeFileNamesIn('file_names')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(20480)
                    ->visibleOn('create')
                    ->required(),
                TextInput::make('file_path')
                    ->label('File (kunci S3)')
                    ->disabled()
                    ->visibleOn('edit'),
                TextInput::make('issuer')
                    ->label('Issuer')
                    ->nullable()
                    ->maxLength(255),
                TextInput::make('project_id')
                    ->label('Project ID')
                    ->numeric()
                    ->nullable()
                    ->helperText('Kosongkan bila bukan per proyek.'),
                TextInput::make('project_code')
                    ->label('Kode proyek (nomor register)')
                    ->nullable()
                    ->maxLength(255)
                    ->visibleOn('create')
                    ->helperText('Kosong = PRJ pada nomor register.'),
                Select::make('status')
                    ->options([
                        DocumentAttachment::STATUS_DRAFT => DocumentAttachment::STATUS_DRAFT,
                        DocumentAttachment::STATUS_SUBMITTED => DocumentAttachment::STATUS_SUBMITTED,
                        DocumentAttachment::STATUS_APPROVED => DocumentAttachment::STATUS_APPROVED,
                        DocumentAttachment::STATUS_REJECTED => DocumentAttachment::STATUS_REJECTED,
                        DocumentAttachment::STATUS_SUPERSEDED => DocumentAttachment::STATUS_SUPERSEDED,
                    ])
                    ->disabled()
                    ->visibleOn('edit')
                    ->helperText('Berubah lewat aksi Submit lampiran, pengajuan persetujuan, dan keputusan ApprovalService.'),
                TextInput::make('register_number')
                    ->label('Nomor register')
                    ->disabled()
                    ->visibleOn('edit'),
                TextInput::make('revision_number')
                    ->label('Revisi')
                    ->numeric()
                    ->disabled()
                    ->visibleOn('edit'),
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
                TextColumn::make('type')
                    ->label('Jenis bukti')
                    ->badge()
                    ->searchable(),
                TextColumn::make('title')
                    ->searchable()
                    ->placeholder('-'),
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
                // P-17 (Task 8): tidak ada aksi Approve/Reject langsung
                // di sini — keputusan hanya lewat ApprovalService dari
                // inbox ApprovalRequestResource. Aksi submit di bawah
                // adalah transisi Draft -> Submitted milik lampiran
                // sendiri; aksi submit_approval mengajukannya ke
                // mesin persetujuan.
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
                            'Lampiran berhasil disubmit.',
                        );
                    }),
                Action::make('submit_approval')
                    ->label('Ajukan persetujuan')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (DocumentAttachment $record): bool {
                        $user = auth()->user();

                        return $record->status === DocumentAttachment::STATUS_SUBMITTED
                            && $user instanceof User
                            && $user->can('update', $record)
                            && app(ApprovalRequestPolicy::class)->submit($user, 'document_attachment');
                    })
                    ->action(static function (DocumentAttachment $record): void {
                        $actor = auth()->user();

                        // Gerbang subjek (update lampiran) + gerbang
                        // pengajuan approval dipanggil eksplisit dari
                        // policy-nya (ruling P-22) — bukan konvensi
                        // ability yang tidak ada untuk subject_key.
                        if (! $actor instanceof User
                            || ! $actor->can('update', $record)
                            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'document_attachment')) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): mixed => app(ApprovalService::class)->submit(
                                DocumentAttachment::class,
                                (int) $record->getKey(),
                                'document_attachment',
                                (int) $actor->getAuthIdentifier(),
                            ),
                            'Lampiran berhasil diajukan untuk persetujuan.',
                        );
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
            'index' => ListDocumentAttachments::route('/'),
            'create' => CreateDocumentAttachment::route('/create'),
            'edit' => EditDocumentAttachment::route('/{record}/edit'),
        ];
    }

    /**
     * Jalankan transisi service dan laporkan hasilnya sebagai notifikasi,
     * mengikuti pola aksi lock Task 6.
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
                ->title('Alasan penolakan wajib diisi.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();
        }
    }
}
