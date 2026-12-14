<?php

namespace App\Domains\Documents\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Filament\Resources\Pages\CreateDocumentTransmittal;
use App\Domains\Documents\Filament\Resources\Pages\ListDocumentTransmittals;
use App\Domains\Documents\Filament\Resources\Pages\ViewDocumentTransmittal;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Services\DocumentTransmittalService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
 * Resource transmittal: surat pengantar pengiriman attachment
 * existing dengan lifecycle Draft -> Sent -> Received.
 *
 * Pembuatan berjalan lewat CreateDocumentTransmittal yang
 * memanggil DocumentTransmittalService::create (proyek ter-scope
 * tanpa Closed, para pihak, repeater opsional attachment awal
 * diteruskan sebagai `attachment_ids` list<int>); form tidak
 * pernah menulis model langsung. Aksi tabel `send`
 * (Draft + can update) dan `confirm_receipt` (Sent + can update)
 * memanggil service yang sama. Halaman view menampilkan baris
 * dokumen lewat infolist (register_number/type/revision_number
 * attachment lewat relasi) dengan aksi tambah/hapus baris khusus
 * Draft yang juga memanggil service.
 *
 * Tidak ada halaman edit dan tidak ada aksi generik
 * edit/delete: mutasi transmittal hanya lewat service (aksi
 * lifecycle + baris). Daftar mengikuti semantik baca lenient
 * entitas baru (pola DocumentRegisterResource): aktor platform
 * tanpa filter; aktor terikat hanya company-nya, dan bila
 * terikat cabang hanya baris branch-nya sendiri atau baris level
 * company (branch null). Jalur tulis strict di service/policy.
 * ProjectForm: select proyek mengecualikan Closed sejak awal
 * (Task 3); service memeriksa ulang semuanya.
 */
class DocumentTransmittalResource extends Resource
{
    protected static ?string $model = DocumentTransmittal::class;

    protected static string|UnitEnum|null $navigationGroup = 'Dokumen & Korespondensi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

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
     * Petakan kode exception domain DocumentTransmittalService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            'TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE', 'TRANSMITTAL_ATTACHMENT_CROSS_PROJECT', 'TRANSMITTAL_ATTACHMENT_DUPLICATE' => 'attachment_ids',
            default => 'status',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Transmittal tidak dapat dibuat untuk proyek Closed.',
            'TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE' => 'Lampiran berada di luar company transmittal.',
            'TRANSMITTAL_ATTACHMENT_CROSS_PROJECT' => 'Lampiran berasal dari proyek lain.',
            'TRANSMITTAL_ATTACHMENT_DUPLICATE' => 'Lampiran yang sama tidak dapat dikirim dua kali dalam satu transmittal.',
            'TRANSMITTAL_NOT_DRAFT' => 'Baris hanya dapat diubah selama transmittal berstatus Draft.',
            'TRANSMITTAL_INVALID_TRANSITION' => 'Transisi status transmittal tidak valid.',
            'TRANSMITTAL_NO_LINES' => 'Transmittal wajib memiliki minimal satu dokumen sebelum dikirim.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data transmittal tidak valid.'],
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

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $projectScopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang transmittal mengikuti proyek.'),
                TextInput::make('sender_name')
                    ->label('Pengirim')
                    ->required()
                    ->maxLength(255),
                TextInput::make('recipient_name')
                    ->label('Penerima')
                    ->required()
                    ->maxLength(255),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
                    ->columnSpanFull(),
                Repeater::make('attachment_ids')
                    ->label('Dokumen yang dikirim (opsional)')
                    ->visibleOn('create')
                    ->schema([
                        Select::make('attachment_id')
                            ->label('Lampiran existing')
                            ->options(static function (): array {
                                $query = DocumentAttachment::query()
                                    ->orderBy('register_number')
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
                                    ->mapWithKeys(static fn (DocumentAttachment $attachment): array => [
                                        (int) $attachment->id => static::attachmentOptionLabel($attachment),
                                    ])
                                    ->all();
                            })
                            ->required()
                            ->searchable()
                            ->preload(),
                    ])
                    ->defaultItems(0)
                    ->columnSpanFull()
                    ->helperText('Attachment existing se-company; attachment berproyek wajib seproyek dengan proyek transmittal. Boleh dikosongkan dan diisi belakangan selama Draft.'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('number')
                    ->label('Nomor transmittal'),
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('sender_name')
                    ->label('Pengirim'),
                TextEntry::make('recipient_name')
                    ->label('Penerima'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        DocumentTransmittal::STATUS_SENT => 'warning',
                        DocumentTransmittal::STATUS_RECEIVED => 'success',
                        default => 'primary',
                    }),
                TextEntry::make('sent_at')
                    ->label('Dikirim pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('received_at')
                    ->label('Diterima pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('receiver.name')
                    ->label('Dikonfirmasi oleh')
                    ->placeholder('-'),
                RepeatableEntry::make('lines')
                    ->label('Dokumen yang dikirim')
                    ->schema([
                        TextEntry::make('attachment.register_number')
                            ->label('Nomor register')
                            ->placeholder('-'),
                        TextEntry::make('attachment.type')
                            ->label('Jenis bukti')
                            ->placeholder('-'),
                        TextEntry::make('attachment.revision_number')
                            ->label('Revisi')
                            ->numeric()
                            ->placeholder('-'),
                        TextEntry::make('notes')
                            ->label('Catatan baris')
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
                    ->label('Nomor transmittal')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('sender_name')
                    ->label('Pengirim')
                    ->searchable(),
                TextColumn::make('recipient_name')
                    ->label('Penerima')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        DocumentTransmittal::STATUS_SENT => 'warning',
                        DocumentTransmittal::STATUS_RECEIVED => 'success',
                        default => 'primary',
                    }),
                TextColumn::make('sent_at')
                    ->label('Dikirim pada')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('received_at')
                    ->label('Diterima pada')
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
                Action::make('send')
                    ->label('Kirim')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(static function (DocumentTransmittal $record): bool {
                        $user = auth()->user();

                        return $record->status === DocumentTransmittal::STATUS_DRAFT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (DocumentTransmittal $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): DocumentTransmittal => app(DocumentTransmittalService::class)
                                ->send((int) $record->getKey(), $actor),
                            'Transmittal berhasil dikirim.',
                        );
                    }),
                Action::make('confirm_receipt')
                    ->label('Konfirmasi terima')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (DocumentTransmittal $record): bool {
                        $user = auth()->user();

                        return $record->status === DocumentTransmittal::STATUS_SENT
                            && $user instanceof User
                            && $user->can('update', $record);
                    })
                    ->action(static function (DocumentTransmittal $record): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): DocumentTransmittal => app(DocumentTransmittalService::class)
                                ->confirmReceipt((int) $record->getKey(), $actor),
                            'Penerimaan transmittal berhasil dikonfirmasi.',
                        );
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * Label opsi attachment untuk select repeater create dan aksi
     * tambah baris: nomor register (fallback judul/nama file/id)
     * plus jenis dan revisi.
     */
    public static function attachmentOptionLabel(DocumentAttachment $attachment): string
    {
        $title = trim((string) ($attachment->register_number ?: $attachment->title ?: $attachment->original_name));

        if ($title === '') {
            $title = '#'.$attachment->id;
        }

        return $title.' ('.$attachment->type.' rev '.$attachment->revision_number.')';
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
            'index' => ListDocumentTransmittals::route('/'),
            'create' => CreateDocumentTransmittal::route('/create'),
            'view' => ViewDocumentTransmittal::route('/{record}'),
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
                ->title('Data transmittal tidak valid.')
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
     * transmittal; kode tak dikenal tampil apa adanya (pola
     * fallback resource lain).
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; transmittal tidak dapat diubah.',
            'TRANSMITTAL_NOT_DRAFT' => 'Baris hanya dapat diubah selama transmittal berstatus Draft.',
            'TRANSMITTAL_INVALID_TRANSITION' => 'Transisi status transmittal tidak valid.',
            'TRANSMITTAL_NO_LINES' => 'Transmittal wajib memiliki minimal satu dokumen sebelum dikirim.',
            'TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE' => 'Lampiran berada di luar company transmittal.',
            'TRANSMITTAL_ATTACHMENT_CROSS_PROJECT' => 'Lampiran berasal dari proyek lain.',
            'TRANSMITTAL_ATTACHMENT_DUPLICATE' => 'Lampiran yang sama sudah ada di transmittal ini.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service transmittal.',
        };
    }
}
