<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\CreateMaterialApproval;
use App\Domains\Procurement\Filament\Resources\Pages\ListMaterialApprovals;
use App\Domains\Procurement\Filament\Resources\Pages\ViewMaterialApproval;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use BackedEnum;
use DomainException;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource submittal material: pengajuan material untuk satu proyek
 * beserta sertifikatnya (Draft -> Submitted -> Approved|Rejected).
 *
 * Pembuatan berjalan lewat CreateMaterialApproval yang memanggil
 * MaterialApprovalService::create (proyek mengecualikan Closed,
 * select material aktif se-scope proyek, RabItem terfilter proyek,
 * baris MRQ hanya dari MRQ Submitted). Halaman view menampilkan
 * sertifikat (nomor register/revisi/status) dengan aksi
 * `attach_certificate` dan `submit_approval` yang memanggil service
 * yang sama; form tidak pernah menulis model langsung. Tidak ada
 * aksi approve/reject langsung di resource ini: keputusan hanya
 * lewat inbox ApprovalService (pola existing).
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan bila
 * terikat cabang hanya baris branch-nya sendiri atau baris level
 * company (branch null). Jalur tulis strict di service/policy.
 * Tidak ada permukaan delete (policy delete selalu false).
 */
class MaterialApprovalResource extends Resource
{
    protected static ?string $model = MaterialApproval::class;

    protected static string|UnitEnum|null $navigationGroup = 'Pengadaan & Gudang';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static ?int $navigationSort = 2;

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
     * Petakan kode exception domain MaterialApprovalService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'MATERIAL_NOT_USABLE' => 'material_id',
            'RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            'MATERIAL_APPROVAL_MATERIAL_MISMATCH' => 'purchase_request_line_id',
            'MATERIAL_APPROVAL_NOT_ATTACHABLE', 'MATERIAL_APPROVAL_NOT_SUBMITTABLE',
            'MATERIAL_APPROVAL_NOT_SUBMITTED', 'MATERIAL_CERTIFICATE_REQUIRED' => 'status',
            default => 'project_id',
        };

        return ValidationException::withMessages([
            $field => [static::domainExceptionTitle($e)],
        ]);
    }

    /**
     * Judul notifikasi manusiawi untuk kode exception domain
     * MaterialApprovalService; kode tak dikenal tampil apa adanya.
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; submittal material tidak dapat diubah/diajukan.',
            'MATERIAL_NOT_USABLE' => 'Material tidak dapat dipakai (terarsip, nonaktif, atau di luar scope proyek).',
            'RAB_ITEM_NOT_USABLE' => 'Item RAB tidak dapat dipakai (terarsip atau berasal dari proyek lain).',
            'MATERIAL_APPROVAL_MATERIAL_MISMATCH' => 'Baris MRQ harus berasal dari MRQ Submitted se-proyek sematerial dengan submittal.',
            'MATERIAL_APPROVAL_NOT_ATTACHABLE' => 'Sertifikat hanya dapat ditambahkan pada submittal Draft/Rejected.',
            'MATERIAL_APPROVAL_NOT_SUBMITTABLE' => 'Submittal hanya dapat diajukan dari status Draft/Rejected.',
            'MATERIAL_APPROVAL_NOT_SUBMITTED' => 'Submittal tidak berstatus Submitted.',
            'MATERIAL_CERTIFICATE_REQUIRED' => 'Submittal wajib memiliki sertifikat yang telah diajukan sebelum approval.',
            'APPROVAL_ALREADY_PENDING' => 'Sudah ada pengajuan approval yang menunggu keputusan untuk submittal ini.',
            'APPROVAL_CHAIN_NOT_CONFIGURED' => 'Rantai approval material_approval belum terkonfigurasi.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'Transisi ditolak oleh service submittal material.',
        };
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
            // Opsi hanya proyek tidak Closed dalam scope lenient
            // aktor (company aktor wajib; aktor terikat cabang
            // hanya proyek cabangnya sendiri atau level company;
            // platform tanpa filter scope). Service tetap memeriksa
            // ulang scope strict + Closed sebelum menulis apa pun.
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
                    ->live()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang submittal mengikuti proyek.'),
                Select::make('material_id')
                    ->label('Material')
                    ->options(static function (Get $get): array {
                        $projectId = $get('project_id');

                        return static::materialOptionsForProject(
                            is_numeric($projectId) ? (int) $projectId : null,
                        );
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya material aktif yang se-scope dengan proyek terpilih.'),
                Select::make('rab_item_id')
                    ->label('Item RAB (opsional, spesifik)')
                    ->options(static function (Get $get): array {
                        $projectId = $get('project_id');

                        return static::rabItemOptionsForProject(
                            is_numeric($projectId) ? (int) $projectId : null,
                        );
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya item RAB milik proyek terpilih. Kosong = submittal umum per material+proyek.'),
                Select::make('purchase_request_line_id')
                    ->label('Baris MRQ (opsional, spesifik)')
                    ->options(static function (Get $get): array {
                        $projectId = $get('project_id');
                        $materialId = $get('material_id');

                        return static::purchaseRequestLineOptionsForProject(
                            is_numeric($projectId) ? (int) $projectId : null,
                            is_numeric($materialId) ? (int) $materialId : null,
                        );
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya baris dari MRQ Submitted milik proyek terpilih untuk material terpilih. Kosong = submittal umum.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('material.code')
                    ->label('Material')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        MaterialApproval::STATUS_APPROVED => 'success',
                        MaterialApproval::STATUS_SUBMITTED => 'primary',
                        MaterialApproval::STATUS_REJECTED => 'danger',
                        default => 'warning',
                    }),
                TextEntry::make('rabItem.code')
                    ->label('Item RAB (spesifik)')
                    ->placeholder('Umum (semua item RAB)'),
                TextEntry::make('purchaseRequestLine.purchaseRequest.number')
                    ->label('MRQ (spesifik)')
                    ->placeholder('Umum (semua baris MRQ)'),
                TextEntry::make('approver.name')
                    ->label('Disetujui oleh')
                    ->placeholder('-'),
                TextEntry::make('approved_at')
                    ->label('Disetujui pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('rejection_reason')
                    ->label('Alasan penolakan')
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('certificates')
                    ->label('Sertifikat material')
                    ->schema([
                        TextEntry::make('register_number')
                            ->label('Nomor register')
                            ->placeholder('-'),
                        TextEntry::make('revision_number')
                            ->label('Revisi')
                            ->numeric()
                            ->placeholder('-'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('issuer')
                            ->label('Penerbit')
                            ->placeholder('-'),
                        TextEntry::make('original_name')
                            ->label('Nama file')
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
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('material.code')
                    ->label('Material')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        MaterialApproval::STATUS_APPROVED => 'success',
                        MaterialApproval::STATUS_SUBMITTED => 'primary',
                        MaterialApproval::STATUS_REJECTED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('approver.name')
                    ->label('Disetujui oleh')
                    ->placeholder('-'),
                TextColumn::make('approved_at')
                    ->label('Disetujui pada')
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
            'index' => ListMaterialApprovals::route('/'),
            'create' => CreateMaterialApproval::route('/create'),
            'view' => ViewMaterialApproval::route('/{record}'),
        ];
    }

    /**
     * Opsi material aktif untuk scope proyek terpilih: se-company
     * dengan proyek dan cabang kompatibel strict (bila proyek
     * terikat cabang, material wajib cabang yang sama) lewat
     * closure query; tanpa proyek terpilih, scope lenient aktor.
     * Material terarsip dikecualikan. Service tetap memeriksa ulang.
     *
     * @return array<int, string>
     */
    private static function materialOptionsForProject(?int $projectId): array
    {
        $query = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id');

        $project = $projectId !== null
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($projectId)
            : null;

        if ($project !== null) {
            $query->where('company_id', (int) $project->company_id);

            if ($project->branch_id !== null) {
                $query->where('branch_id', (int) $project->branch_id);
            }
        } else {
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
        }

        return $query->get()
            ->mapWithKeys(static fn (Material $material): array => [
                (int) $material->id => trim((string) $material->code).' — '.trim((string) $material->name),
            ])
            ->all();
    }

    /**
     * Opsi item RAB untuk proyek terpilih; tanpa proyek terpilih,
     * scope lenient aktor (se-company). Item RAB terarsip
     * dikecualikan. Service tetap memeriksa ulang semuanya.
     *
     * @return array<int, string>
     */
    private static function rabItemOptionsForProject(?int $projectId): array
    {
        $query = RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->orderBy('id');

        if ($projectId !== null) {
            $query->where('project_id', $projectId);
        } else {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);
            }
        }

        return $query->get()
            ->mapWithKeys(static fn (RabItem $rabItem): array => [
                (int) $rabItem->id => trim((string) $rabItem->code).' — '.trim((string) $rabItem->name),
            ])
            ->all();
    }

    /**
     * Opsi baris MRQ hanya dari MRQ Submitted untuk proyek terpilih
     * (dan material terpilih bila sudah dipilih). Baris terarsip dan
     * header terarsip dikecualikan. Service tetap memeriksa ulang
     * semuanya sebelum menulis apa pun.
     *
     * @return array<int, string>
     */
    private static function purchaseRequestLineOptionsForProject(?int $projectId, ?int $materialId): array
    {
        $query = PurchaseRequestLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereHas('purchaseRequest', static function (Builder $query) use ($projectId): void {
                $query->where('status', PurchaseRequest::STATUS_SUBMITTED);

                if ($projectId !== null) {
                    $query->where('project_id', $projectId);
                }
            })
            ->orderBy('id')
            ->with('purchaseRequest');

        if ($materialId !== null) {
            $query->where('material_id', $materialId);
        } elseif ($projectId !== null) {
            $project = Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($projectId);

            if ($project !== null) {
                $query->where('company_id', (int) $project->company_id);
            }
        } else {
            $actor = auth()->user();

            if ($actor instanceof User && $actor->company_id !== null) {
                $query->where('company_id', (int) $actor->company_id);
            }
        }

        return $query->get()
            ->mapWithKeys(static fn (PurchaseRequestLine $line): array => [
                (int) $line->id => trim((string) $line->purchaseRequest?->number).' — baris #'.(int) $line->id,
            ])
            ->all();
    }
}
