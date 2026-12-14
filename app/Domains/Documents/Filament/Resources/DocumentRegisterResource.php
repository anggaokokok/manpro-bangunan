<?php

namespace App\Domains\Documents\Filament\Resources;

use App\Domains\Documents\Filament\Resources\Pages\ListDocumentRegister;
use App\Domains\Documents\Filament\Resources\Pages\ViewDocumentRegister;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Master\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * Register dokumen proyek: proyeksi baca murni atas tabel
 * `document_attachments` existing — tidak ada tabel, model,
 * migrasi, permission, atau policy baru. Satu tempat baca untuk
 * menemukan semua bukti proyek (shop drawing, spesifikasi, foto,
 * surat jalan, dst.) tanpa menyalin metadata file ke tempat lain.
 *
 * Gerbang policy yang dipakai adalah DocumentAttachmentPolicy
 * existing apa adanya (view lenient + scope privatnya tidak
 * diubah): daftar mengikuti pola
 * DocumentAttachmentResource::getEloquentQuery (company aktor
 * wajib; aktor terikat cabang: branch null atau branch sama;
 * platform tanpa filter) ditambah `project_id IS NOT NULL` —
 * attachment tanpa proyek tetap hanya di resource attachment
 * generik. Mutasi dokumen tetap lewat resource pemiliknya;
 * resource ini hanya mendaftarkan pages index/view.
 *
 * Dokumen proyek Closed tetap dapat dibaca di sini (riwayat
 * bukti proyek selesai harus dapat diaudit): penutupan proyek
 * hanya menutup mutasi generik, bukan baca. Baris Superseded
 * tetap terlihat sebagai histori; status hanya dipersempit
 * lewat filter bila pengguna memilihnya.
 */
class DocumentRegisterResource extends Resource
{
    protected static ?string $model = DocumentAttachment::class;

    protected static string|UnitEnum|null $navigationGroup = 'Dokumen & Korespondensi';

    protected static ?string $navigationLabel = 'Register Dokumen';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $modelLabel = 'Register Dokumen';

    protected static ?string $pluralModelLabel = 'Register Dokumen';

    /**
     * Query register: proyeksi baca per proyek dengan filter
     * scope lenient existing yang identik dengan pola
     * DocumentAttachmentResource, tanpa formula baru.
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
        $query = parent::getEloquentQuery()
            ->whereNotNull('project_id');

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
     * Form hanya dipakai sebagai tampilan detail halaman view
     * (pola AuditLogResource): seluruh metadata attachment dari
     * kolom existing apa adanya, semua field dinonaktifkan.
     *
     * Field relasi dot-notation (`approvedBy.name` dst.) diisi
     * lewat formatStateUsing dari record: pengisian state schema
     * dari record tidak menembus relasi (state relasi terisi
     * null), jadi tanpa closure ini nama approver/pengunggah
     * tampil kosong di halaman view.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('register_number')
                    ->label('Nomor register')
                    ->disabled(),
                TextInput::make('project.code')
                    ->label('Proyek')
                    ->disabled()
                    ->formatStateUsing(static fn (mixed $state, ?DocumentAttachment $record): ?string => $record?->project?->code),
                TextInput::make('company.name')
                    ->label('Company')
                    ->disabled()
                    ->formatStateUsing(static fn (mixed $state, ?DocumentAttachment $record): ?string => $record?->company?->name),
                TextInput::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company')
                    ->disabled()
                    ->formatStateUsing(static fn (mixed $state, ?DocumentAttachment $record): ?string => $record?->branch?->code),
                TextInput::make('type')
                    ->label('Jenis bukti')
                    ->disabled(),
                TextInput::make('title')
                    ->label('Judul')
                    ->disabled(),
                TextInput::make('original_name')
                    ->label('Nama file asli')
                    ->disabled(),
                TextInput::make('issuer')
                    ->label('Issuer')
                    ->disabled(),
                TextInput::make('attachable_type')
                    ->label('Subjek (tipe)')
                    ->disabled(),
                TextInput::make('attachable_id')
                    ->label('Subjek (ID)')
                    ->numeric()
                    ->disabled(),
                TextInput::make('revision_number')
                    ->label('Revisi')
                    ->numeric()
                    ->disabled(),
                TextInput::make('status')
                    ->label('Status')
                    ->disabled(),
                TextInput::make('supersedes.register_number')
                    ->label('Menggantikan')
                    ->placeholder('-')
                    ->disabled()
                    ->formatStateUsing(static fn (mixed $state, ?DocumentAttachment $record): ?string => $record?->supersedes?->register_number),
                Textarea::make('rejection_reason')
                    ->label('Alasan penolakan')
                    ->disabled(),
                TextInput::make('uploadedBy.name')
                    ->label('Diunggah oleh')
                    ->disabled()
                    ->formatStateUsing(static fn (mixed $state, ?DocumentAttachment $record): ?string => $record?->uploadedBy?->name),
                TextInput::make('approvedBy.name')
                    ->label('Disetujui oleh')
                    ->disabled()
                    ->formatStateUsing(static fn (mixed $state, ?DocumentAttachment $record): ?string => $record?->approvedBy?->name),
                DateTimePicker::make('submitted_at')
                    ->label('Disubmit pada')
                    ->disabled(),
                DateTimePicker::make('approved_at')
                    ->label('Disetujui pada')
                    ->disabled(),
                TextInput::make('file_path')
                    ->label('File (kunci S3)')
                    ->disabled(),
                DateTimePicker::make('created_at')
                    ->label('Dibuat pada')
                    ->disabled(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('register_number')
                    ->label('Nomor register')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('type')
                    ->label('Jenis bukti')
                    ->badge(),
                TextColumn::make('title')
                    ->label('Judul')
                    ->state(static fn (DocumentAttachment $record): ?string => $record->title ?: $record->original_name)
                    ->searchable(['title', 'original_name'])
                    ->placeholder('-'),
                TextColumn::make('attachable_type')
                    ->label('Subjek')
                    ->state(static function (DocumentAttachment $record): string {
                        // Teks attachable_type terpendek + id,
                        // tanpa query lintas domain untuk nama
                        // subjek (spec §11.2): register tidak
                        // mengintip tabel domain lain.
                        return $record->attachable_type
                            ? class_basename($record->attachable_type).' #'.$record->attachable_id
                            : '-';
                    }),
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
                TextColumn::make('approvedBy.name')
                    ->label('Disetujui oleh')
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
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('project')
                    ->label('Proyek')
                    ->relationship('project', 'code', modifyQueryUsing: static function (Builder $query): Builder {
                        // Opsi proyek dibatasi scope lenient
                        // aktor (pola resource existing): company
                        // aktor wajib; aktor terikat cabang hanya
                        // proyek cabangnya sendiri atau level
                        // company (branch null). Platform tanpa
                        // filter.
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
                    ->preload(),
                SelectFilter::make('type')
                    ->label('Jenis bukti')
                    ->options(array_combine(DocumentAttachment::TYPES, DocumentAttachment::TYPES)),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        DocumentAttachment::STATUS_DRAFT => DocumentAttachment::STATUS_DRAFT,
                        DocumentAttachment::STATUS_SUBMITTED => DocumentAttachment::STATUS_SUBMITTED,
                        DocumentAttachment::STATUS_APPROVED => DocumentAttachment::STATUS_APPROVED,
                        DocumentAttachment::STATUS_REJECTED => DocumentAttachment::STATUS_REJECTED,
                        DocumentAttachment::STATUS_SUPERSEDED => DocumentAttachment::STATUS_SUPERSEDED,
                    ]),
                Filter::make('created_at')
                    ->label('Tanggal dibuat')
                    ->form([
                        DatePicker::make('from')
                            ->label('Dari'),
                        DatePicker::make('until')
                            ->label('Sampai'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['from'] ?? null,
                                static fn (Builder $query, mixed $value): Builder => $query->whereDate('created_at', '>=', $value),
                            )
                            ->when(
                                $data['until'] ?? null,
                                static fn (Builder $query, mixed $value): Builder => $query->whereDate('created_at', '<=', $value),
                            );
                    }),
            ])
            ->actions([
                ViewAction::make(),
                Action::make('download')
                    ->label('Unduh')
                    ->visible(static function (DocumentAttachment $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && $user->can('view', $record);
                    })
                    ->action(static function (DocumentAttachment $record) {
                        $actor = auth()->user();

                        // Pemeriksaan policy per record di dalam
                        // aksi (pola aksi submit existing): unduhan
                        // tidak boleh menjadi bypass baca terakhir.
                        if (! $actor instanceof User || ! $actor->can('view', $record)) {
                            abort(403);
                        }

                        // Streaming oleh Flyctl `download` dari
                        // disk s3, bukan dimuat ke memori aplikasi.
                        return Storage::disk('s3')->download(
                            $record->file_path,
                            $record->original_name ?? basename((string) $record->file_path),
                        );
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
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
            'index' => ListDocumentRegister::route('/'),
            'view' => ViewDocumentRegister::route('/{record}'),
        ];
    }
}
