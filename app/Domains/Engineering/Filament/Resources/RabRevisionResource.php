<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Engineering\Filament\Resources\Pages\CreateRabRevision;
use App\Domains\Engineering\Filament\Resources\Pages\ListRabRevisions;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Engineering\Services\ScheduleCurveService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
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
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Resource revisi RAB: pembuatan digerbang permission
 * engineering.rab-revisions.* lewat RabRevisionPolicy dan
 * berjalan lewat RabRevisionService::createDraft sebagai
 * satu-satunya pembuat revisi (nomor urut berikutnya per proyek
 * dihitung service dalam transaksi terkunci).
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource/ContractResource): aktor platform tanpa
 * filter; aktor terikat hanya company-nya, dan bila terikat
 * cabang hanya baris branch-nya sendiri atau baris level company
 * (branch null).
 *
 * Tidak ada halaman edit/hapus pada tahap ini: service belum
 * memiliki method pengubah revisi, dan aksi hapus revisi tidak
 * disediakan. Aksi tabel submit_approval (Task 6) mengajukan
 * revisi Draft/Rejected ke ApprovalService; tidak ada aksi
 * approve/reject di resource ini. Aksi generate_curve (Task 10,
 * fix wave final) membuat snapshot kurva-S rencana revisi
 * Approved lewat ScheduleCurveService::generateForRevision dan
 * digerbang permission engineering.schedule-curves.generate
 * (visible DAN handler) di samping Approved+strict-scope; actor
 * view-only tidak dapat men-generate. Status serta total
 * nominal/bobot hanya ditampilkan read-only.
 */
class RabRevisionResource extends Resource
{
    protected static ?string $model = RabRevision::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static ?int $navigationSort = 1;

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
            'RAB_REVISION_CONTRACT_OUT_OF_SCOPE' => 'contract_id',
            'RAB_REVISION_NOT_DRAFT', 'RAB_REVISION_NOT_APPROVED' => 'status',
            default => 'title',
        };

        $messages = [
            'RAB_REVISION_CONTRACT_OUT_OF_SCOPE' => 'Kontrak harus milik proyek yang dipilih.',
            'RAB_REVISION_NOT_DRAFT' => 'Revisi yang bukan Draft tidak dapat diubah.',
            'RAB_REVISION_NOT_APPROVED' => 'Hanya revisi Approved yang dapat disalin.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data revisi RAB tidak valid.'],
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

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', $scopeLookup)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Company/cabang dan mata uang revisi mengikuti proyek.'),
                TextInput::make('title')
                    ->label('Judul revisi')
                    ->required()
                    ->maxLength(255),
                Select::make('contract_id')
                    ->label('Kontrak (snapshot tautan)')
                    ->relationship('contract', 'number', $scopeLookup)
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional. Bila diisi wajib kontrak milik proyek yang dipilih.'),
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
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable(),
                TextColumn::make('revision_number')
                    ->label('Revisi ke-')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('title')
                    ->label('Judul')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contract.number')
                    ->label('Kontrak')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        RabRevision::STATUS_APPROVED => 'success',
                        RabRevision::STATUS_SUBMITTED => 'primary',
                        RabRevision::STATUS_REJECTED => 'danger',
                        RabRevision::STATUS_SUPERSEDED => 'gray',
                        default => 'warning',
                    }),
                TextColumn::make('total_amount')
                    ->label('Total RAB')
                    ->state(static fn (RabRevision $record): string => $record->totalAmount())
                    ->numeric(2),
                TextColumn::make('total_weight')
                    ->label('Total bobot (%)')
                    ->state(static function (RabRevision $record): string {
                        $total = '0.0000';

                        foreach ($record->items()->get() as $item) {
                            $total = bcadd($total, (string) $item->weight_percent, 4);
                        }

                        return bcadd($total, '0', 4);
                    })
                    ->numeric(4),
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
                // ApprovalRequestResource (handler Task 6 yang
                // memfinalisasi revisi).
                Action::make('submit_approval')
                    ->label('Ajukan persetujuan')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (RabRevision $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && in_array($record->status, [RabRevision::STATUS_DRAFT, RabRevision::STATUS_REJECTED], true)
                            && $user->can('engineering.rab-revisions.update')
                            && app(ApprovalRequestPolicy::class)->submit($user, 'rab_revision');
                    })
                    ->action(static function (RabRevision $record): void {
                        $actor = auth()->user();

                        // Gerbang permission update revisi + gerbang
                        // pengajuan approval (ruling P-22); service
                        // memeriksa ulang scope strict terhadap revisi.
                        if (! $actor instanceof User
                            || ! $actor->can('engineering.rab-revisions.update')
                            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'rab_revision')) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): mixed => app(RabRevisionService::class)
                                ->submitForApproval((int) $record->getKey(), $actor),
                            'Revisi RAB berhasil diajukan untuk persetujuan.',
                            'Anda tidak berhak mengajukan revisi ini.',
                        );
                    }),
                Action::make('generate_curve')
                    ->label('Buat kurva-S')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->visible(static function (RabRevision $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && $user->can('engineering.schedule-curves.generate')
                            && $record->status === RabRevision::STATUS_APPROVED
                            && static::withinStrictScope($user, $record);
                    })
                    ->action(static function (RabRevision $record): void {
                        $actor = auth()->user();

                        // Visible hanya bila berpermission generate,
                        // Approved, dan actor strict-scope; service
                        // memeriksa ulang scope strict dan status
                        // Approved (otoritas generateForRevision).
                        if (! $actor instanceof User
                            || ! $actor->can('engineering.schedule-curves.generate')
                            || $record->status !== RabRevision::STATUS_APPROVED
                            || ! static::withinStrictScope($actor, $record)) {
                            abort(403);
                        }

                        static::runTransition(
                            static fn (): mixed => app(ScheduleCurveService::class)
                                ->generateForRevision((int) $record->getKey(), $actor),
                            'Kurva-S rencana berhasil dibuat.',
                            'Anda tidak berhak membuat kurva-S revisi ini.',
                        );
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * Scope strict terhadap revisi mengikuti semantik
     * ChecksCompanyBranch::withinScope: aktor platform lolos,
     * company wajib sama, aktor branch-null lolos, selain itu
     * branch wajib sama (record branch-null ditolak untuk aktor
     * terikat cabang).
     */
    private static function withinStrictScope(User $user, RabRevision $record): bool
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
     * notifikasi (pola DocumentAttachmentResource::runTransition).
     */
    private static function runTransition(callable $transition, string $successMessage, string $authorizationMessage): void
    {
        try {
            $transition();
            Notification::make()
                ->title($successMessage)
                ->success()
                ->send();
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
        } catch (AuthorizationException) {
            Notification::make()
                ->title($authorizationMessage)
                ->danger()
                ->send();
        }
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListRabRevisions::route('/'),
            'create' => CreateRabRevision::route('/create'),
        ];
    }
}
