<?php

namespace App\Domains\Platform\Approvals\Filament\Resources;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\ListApprovalRequests;
use App\Domains\Platform\Approvals\Filament\Resources\Pages\ViewApprovalRequest;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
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
 * Inbox persetujuan: aksi Approve/Reject memanggil ApprovalService
 * dengan user terautentikasi, digerbang ApprovalRequestPolicy
 * (permission + scope + bukan pembuat) dan diperiksa ulang oleh
 * service (termasuk peran snapshot step/delegasi). Pengajuan baru
 * tidak dibuat dari resource ini — lewat aksi resource subjek
 * (mis. lampiran) yang memanggil ApprovalService::submit.
 */
class ApprovalRequestResource extends Resource
{
    protected static ?string $model = ApprovalRequest::class;

    protected static string|UnitEnum|null $navigationGroup = 'Platform & Sistem';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckCircle;

    protected static ?int $navigationSort = 5;

    /**
     * Daftar mengikuti predikat ChecksCompanyBranch yang sama dengan
     * policy: aktor platform melihat semua; aktor company-bound
     * hanya company-nya, dan bila terikat cabang hanya cabangnya.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $actor = auth()->user();

        if ($actor instanceof User && $actor->company_id !== null) {
            $query->where('company_id', (int) $actor->company_id);

            if ($actor->branch_id !== null) {
                $query->where('branch_id', (int) $actor->branch_id);
            }
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('subject_type')
                    ->disabled(),
                TextInput::make('subject_id')
                    ->numeric()
                    ->disabled(),
                TextInput::make('subject_key')
                    ->disabled(),
                TextInput::make('submittedBy.name')
                    ->label('Diajukan oleh')
                    ->disabled(),
                Select::make('status')
                    ->options([
                        ApprovalRequest::STATUS_PENDING => ApprovalRequest::STATUS_PENDING,
                        ApprovalRequest::STATUS_APPROVED => ApprovalRequest::STATUS_APPROVED,
                        ApprovalRequest::STATUS_REJECTED => ApprovalRequest::STATUS_REJECTED,
                    ])
                    ->disabled(),
                DateTimePicker::make('submitted_at')
                    ->disabled(),
                Repeater::make('steps')
                    ->label('Rantai persetujuan (snapshot saat pengajuan)')
                    ->schema([
                        TextInput::make('role_name')
                            ->label('Peran')
                            ->disabled(),
                        TextInput::make('label')
                            ->disabled(),
                        TextInput::make('status')
                            ->disabled(),
                        TextInput::make('acted_by')
                            ->label('Bertindak (ID)')
                            ->disabled(),
                        TextInput::make('on_behalf_of')
                            ->label('Atas nama (ID)')
                            ->disabled(),
                        Textarea::make('note')
                            ->disabled(),
                    ])
                    ->disabled(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('Company')
                    ->sortable(),
                TextColumn::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company')
                    ->searchable(),
                TextColumn::make('subject_key')
                    ->label('Subjek')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('subject_type')
                    ->label('Tipe subjek')
                    ->searchable(),
                TextColumn::make('subject_id')
                    ->label('ID subjek')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('submittedBy.name')
                    ->label('Diajukan oleh')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        ApprovalRequest::STATUS_APPROVED => 'success',
                        ApprovalRequest::STATUS_REJECTED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('submitted_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->actions([
                Action::make('approve')
                    ->label('Approve')
                    ->color('success')
                    ->form([
                        Textarea::make('note')
                            ->label('Catatan')
                            ->nullable()
                            ->maxLength(1000),
                    ])
                    ->visible(static function (ApprovalRequest $record): bool {
                        $user = auth()->user();

                        return $record->status === ApprovalRequest::STATUS_PENDING
                            && $user instanceof User
                            && $user->can('approve', $record);
                    })
                    ->action(static function (ApprovalRequest $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('approve', $record)) {
                            abort(403);
                        }

                        static::runDecision(
                            static fn (): mixed => app(ApprovalService::class)->approve(
                                (int) $record->getKey(),
                                (int) $actor->getAuthIdentifier(),
                                isset($data['note']) && is_string($data['note']) ? $data['note'] : null,
                            ),
                            'Pengajuan berhasil diapprove.',
                        );
                    }),
                Action::make('reject')
                    ->label('Reject')
                    ->color('danger')
                    ->form([
                        Textarea::make('reason')
                            ->label('Alasan penolakan')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->visible(static function (ApprovalRequest $record): bool {
                        $user = auth()->user();

                        return $record->status === ApprovalRequest::STATUS_PENDING
                            && $user instanceof User
                            && $user->can('reject', $record);
                    })
                    ->action(static function (ApprovalRequest $record, array $data): void {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('reject', $record)) {
                            abort(403);
                        }

                        static::runDecision(
                            static fn (): mixed => app(ApprovalService::class)->reject(
                                (int) $record->getKey(),
                                (int) $actor->getAuthIdentifier(),
                                (string) ($data['reason'] ?? ''),
                            ),
                            'Pengajuan berhasil direject.',
                        );
                    }),
            ])
            ->bulkActions([
                //
            ])
            ->defaultSort('submitted_at', 'desc');
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListApprovalRequests::route('/'),
            'view' => ViewApprovalRequest::route('/{record}'),
        ];
    }

    /**
     * Jalankan keputusan service dan laporkan hasilnya sebagai
     * notifikasi (pola aksi lock Task 6): kegagalan domain/otorisasi
     * tidak pernah disembunyikan sebagai sukses.
     */
    private static function runDecision(callable $decision, string $successMessage): void
    {
        try {
            $decision();
            Notification::make()
                ->title($successMessage)
                ->success()
                ->send();
        } catch (ValidationException) {
            Notification::make()
                ->title('Alasan penolakan wajib diisi.')
                ->danger()
                ->send();
        } catch (DomainException|AuthorizationException $e) {
            Notification::make()
                ->title($e->getMessage() !== '' ? $e->getMessage() : 'Keputusan ditolak oleh mesin persetujuan.')
                ->danger()
                ->send();
        }
    }
}
