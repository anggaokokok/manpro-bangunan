<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Filament\Resources\Pages\CreateShopDrawing;
use App\Domains\Engineering\Filament\Resources\Pages\EditShopDrawing;
use App\Domains\Engineering\Filament\Resources\Pages\ListShopDrawings;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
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
 * Resource shop drawing: model DocumentAttachment yang dibatasi
 * type = `shop_drawing`, digerbang DocumentAttachmentPolicy
 * existing (documents.attachments.manage + scope lampiran) —
 * shop drawing adalah permukaan khusus atas entitas lampiran yang
 * sama, bukan entitas/permission baru.
 *
 * Pembuatan berjalan lewat CreateShopDrawing::handleRecordCreation
 * yang memanggil ShopDrawingService::submitForApproval sebagai
 * satu-satunya pembuat (storeFile kanonis -> attach -> submit
 * lampiran -> ApprovalService subject_key `shop_drawing`). Tidak
 * ada aksi approve/reject/submit di resource ini: keputusan hanya
 * lewat ApprovalService dari inbox ApprovalRequestResource (P-17),
 * dan pengajuan ulang lampiran Submitted yang terputus di tengah
 * rantai tetap jalur approval existing di resource lampiran umum.
 *
 * Daftar mengikuti semantik baca lenient pola attachment
 * (DocumentAttachmentResource::getEloquentQuery): aktor platform
 * tanpa filter; aktor terikat hanya company-nya, dan bila terikat
 * cabang hanya baris branch-nya sendiri atau baris level company
 * (branch null). Jalur submit-nya strict di service.
 */
class ShopDrawingResource extends Resource
{
    protected static ?string $model = DocumentAttachment::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static ?string $navigationLabel = 'Shop Drawing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static ?int $navigationSort = 8;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $modelLabel = 'Shop Drawing';

    protected static ?string $pluralModelLabel = 'Shop Drawing';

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
            ->where('type', 'shop_drawing');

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
     * Petakan kode exception domain ShopDrawingService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $messages = [
            'SHOP_DRAWING_NOT_REQUIRED' => 'Item ini tidak wajib shop drawing.',
            'RAB_REVISION_NOT_APPROVED' => 'Shop drawing hanya dapat diajukan untuk item dari revisi RAB yang sudah Approved.',
            'SHOP_DRAWING_ALREADY_PENDING' => 'Item ini masih memiliki shop drawing yang menunggu persetujuan.',
            'APPROVAL_CHAIN_NOT_CONFIGURED' => 'Rantai persetujuan shop drawing belum dikonfigurasi untuk scope item ini.',
        ];

        return ValidationException::withMessages([
            'rab_item_id' => [$messages[$e->getMessage()] ?? 'Pengajuan shop drawing tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('rab_item_id')
                    ->label('Item RAB wajib shop drawing')
                    ->options(static function (): array {
                        $actor = auth()->user();

                        // Opsi hanya item berflag dari revisi
                        // Approved, ter-scope perusahaan aktor
                        // (baca lenient pola attachment: cabang
                        // aktor melihat baris cabangnya sendiri
                        // atau level company). Item terarsip tidak
                        // muncul (scope soft-delete model); service
                        // tetap memeriksa ulang semuanya secara
                        // strict sebelum menyimpan file.
                        $query = RabItem::query()
                            ->where('requires_shop_drawing', true)
                            ->whereHas('rabRevision', static fn (Builder $query): Builder => $query->where('status', RabRevision::STATUS_APPROVED));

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
                    ->helperText('Hanya item berflag wajib shop drawing dari revisi Approved pada scope Anda.'),
                FileUpload::make('file')
                    ->label('File shop drawing')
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
                    ->helperText('Berubah hanya lewat keputusan ApprovalService.'),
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
                // Tidak ada aksi approve/reject/submit di resource
                // ini: pembuatan sudah mengajukan approval lewat
                // ShopDrawingService, dan keputusan hanya lewat
                // ApprovalService dari inbox ApprovalRequestResource.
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
            'index' => ListShopDrawings::route('/'),
            'create' => CreateShopDrawing::route('/create'),
            'edit' => EditShopDrawing::route('/{record}/edit'),
        ];
    }
}
