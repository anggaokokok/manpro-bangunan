<?php

namespace App\Domains\Contract\Filament\Resources;

use App\Domains\Contract\Filament\Resources\Pages\CreateContractAmendment;
use App\Domains\Contract\Filament\Resources\Pages\ListContractAmendments;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Contract\Services\ContractAmendmentService;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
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
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource adendum kontrak (VO): pembuatan lewat
 * ContractAmendmentService::createFromVariation (amendment Draft +
 * revisi salinan Draft dalam satu transaksi); aksi tabel
 * submit_approval meneruskan ke submitForApproval amendment yang
 * pada gilirannya mengajukan revisi salinan lewat
 * RabRevisionService (chain `rab_revision` — tidak ada keputusan
 * approval di resource ini).
 *
 * Form edit amendment TIDAK disediakan (Task 12): isi VO diubah
 * dengan mengedit item revisi salinan lewat RabItemResource, bukan
 * lewat amendment; karena itu permission
 * contract.amendments.update tidak ada di katalog (preflight C-12).
 * Aksi hapus juga TIDAK disediakan (fix wave final): menghapus
 * amendment Draft/Rejected akan meninggalkan revisi salinannya
 * yatim — amendment beserta salinannya tetap ada dan mengikuti
 * jalur normal (salinan hanya berubah lewat jalur
 * amendment/revision existing); permission
 * contract.amendments.delete dicabut dari katalog.
 * Gerbang policy mengikuti ContractAmendmentPolicy (baca lenient
 * terhadap kontrak induk; aksi submit digerbang scope strict +
 * gerbang pengajuan approval rab_revision, service memeriksa ulang).
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ContractResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch null). Model
 * ContractAmendment tidak memakai BranchScope strict.
 */
class ContractAmendmentResource extends Resource
{
    protected static ?string $model = ContractAmendment::class;

    protected static string|UnitEnum|null $navigationGroup = 'Proyek & Kontrak';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentPlus;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'title';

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
     * Petakan kode exception domain service menjadi error field form
     * agar kegagalan bisnis tampil sebagai validation error, bukan
     * HTTP 500 (pola resource lain untuk DomainException).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'CONTRACT_AMENDMENT_SOURCE_OUT_OF_SCOPE', 'RAB_REVISION_NOT_APPROVED' => 'source_rab_revision_id',
            'CONTRACT_AMENDMENT_NO_RESULT_REVISION' => 'rab_revision_id',
            default => 'title',
        };

        $messages = [
            'CONTRACT_AMENDMENT_SOURCE_OUT_OF_SCOPE' => 'Revisi sumber harus milik proyek yang sama dengan kontrak terpilih.',
            'RAB_REVISION_NOT_APPROVED' => 'Revisi sumber VO harus berstatus Approved.',
            'CONTRACT_AMENDMENT_NO_RESULT_REVISION' => 'Amendment belum tertaut ke revisi hasil VO.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data adendum tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $scopeLookup = static function (Builder $query): Builder {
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

        $approvedSourceLookup = static function (Builder $query) use ($scopeLookup): Builder {
            return $scopeLookup($query->where('status', RabRevision::STATUS_APPROVED));
        };

        return $schema
            ->components([
                Select::make('contract_id')
                    ->label('Kontrak')
                    ->relationship('contract', 'number', $scopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Company/cabang adendum mengikuti kontrak.'),
                Select::make('source_rab_revision_id')
                    ->label('Revisi sumber (Approved)')
                    ->relationship('sourceRabRevision', 'title', $approvedSourceLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Revisi sumber harus milik proyek yang sama dengan kontrak terpilih.'),
                TextInput::make('title')
                    ->label('Judul VO')
                    ->required()
                    ->maxLength(255),
                Textarea::make('reason')
                    ->label('Alasan VO')
                    ->required()
                    ->columnSpanFull(),
                DatePicker::make('effective_date')
                    ->label('Tanggal efektif')
                    ->nullable(),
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
                TextColumn::make('number')
                    ->label('Nomor adendum')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contract.number')
                    ->label('Kontrak')
                    ->searchable(),
                TextColumn::make('title')
                    ->label('Judul VO')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('sourceRabRevision.revision_number')
                    ->label('Revisi sumber')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('rabRevision.revision_number')
                    ->label('Revisi hasil')
                    ->numeric()
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('change_amount')
                    ->label('Delta nilai')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('effective_date')
                    ->label('Tanggal efektif')
                    ->date()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        ContractAmendment::STATUS_APPROVED => 'success',
                        ContractAmendment::STATUS_REJECTED => 'danger',
                        default => 'warning',
                    }),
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
                // Tidak ada aksi approve/reject di resource ini:
                // keputusan hanya lewat ApprovalService dari inbox
                // ApprovalRequestResource (handler yang memfinalisasi
                // revisi salinan lalu memirror ke amendment).
                Action::make('submit_approval')
                    ->label('Ajukan persetujuan')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (ContractAmendment $record): bool {
                        $user = auth()->user();
                        $revisionStatus = $record->rabRevision?->status;

                        return $user instanceof User
                            && in_array($record->status, [ContractAmendment::STATUS_DRAFT, ContractAmendment::STATUS_REJECTED], true)
                            && in_array($revisionStatus, [RabRevision::STATUS_DRAFT, RabRevision::STATUS_REJECTED], true)
                            && static::withinStrictScope($user, $record)
                            && app(ApprovalRequestPolicy::class)->submit($user, 'rab_revision');
                    })
                    ->action(static function (ContractAmendment $record): void {
                        $actor = auth()->user();
                        $revisionStatus = $record->rabRevision?->status;

                        // Gerbang strict-scope amendment + gerbang
                        // pengajuan approval rab_revision; service
                        // memeriksa ulang keduanya terhadap revisi.
                        if (! $actor instanceof User
                            || ! in_array($record->status, [ContractAmendment::STATUS_DRAFT, ContractAmendment::STATUS_REJECTED], true)
                            || ! in_array($revisionStatus, [RabRevision::STATUS_DRAFT, RabRevision::STATUS_REJECTED], true)
                            || ! static::withinStrictScope($actor, $record)
                            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'rab_revision')) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): mixed => app(ContractAmendmentService::class)
                                ->submitForApproval((int) $record->getKey(), $actor),
                            'Adendum VO berhasil diajukan untuk persetujuan.',
                            'Anda tidak berhak mengajukan adendum ini.',
                        );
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
            'index' => ListContractAmendments::route('/'),
            'create' => CreateContractAmendment::route('/create'),
        ];
    }

    /**
     * Scope strict terhadap amendment mengikuti semantik
     * ChecksCompanyBranch::withinScope: aktor platform lolos,
     * company wajib sama, aktor branch-null lolos, selain itu
     * branch wajib sama (record branch-null ditolak untuk aktor
     * terikat cabang).
     */
    private static function withinStrictScope(User $user, ContractAmendment $record): bool
    {
        if ($user->company_id === null) {
            return true;
        }

        if ((int) $user->company_id !== (int) $record->company_id) {
            return false;
        }

        if ($user->branch_id === null) {
            return true;
        }

        return (int) $user->branch_id === (int) $record->branch_id;
    }

    /**
     * Jalankan transisi service dan laporkan hasilnya sebagai
     * notifikasi (pola aksi transisi resource lain).
     */
    private static function runTransition(callable $transition, string $successMessage, string $authorizationMessage): void
    {
        try {
            $transition();
            Notification::make()
                ->title($successMessage)
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException $e) {
            Notification::make()
                ->title($e->getMessage())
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
