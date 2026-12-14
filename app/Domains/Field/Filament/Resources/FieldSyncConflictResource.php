<?php

namespace App\Domains\Field\Filament\Resources;

use App\Domains\Field\Filament\Resources\Pages\ListFieldSyncConflicts;
use App\Domains\Field\Filament\Resources\Pages\ViewFieldSyncConflict;
use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Field\Services\FieldSyncService;
use App\Domains\Master\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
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
use UnitEnum;

/**
 * Resource antrean konflik sinkronisasi offline: list/view
 * saja + aksi resolve (penandaan lewat FieldSyncService::
 * resolveConflict). Tanpa create/edit/hapus generik — baris
 * konflik hanya lahir dari kegagalan sinkron dan koreksi
 * data lapangan dilakukan manusia lewat resource biasa.
 * Payload ditampilkan sebagai ringkasan JSON (tanpa isi
 * berkas) untuk dasar koreksi manual.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau
 * baris level company (branch null). Resolve memeriksa ulang
 * policy update (strict + proyek bukan Closed) di resource
 * dan scope/Open di service.
 */
class FieldSyncConflictResource extends Resource
{
    protected static ?string $model = FieldSyncConflict::class;

    protected static ?string $navigationLabel = 'Konflik Sinkronisasi';

    protected static ?string $modelLabel = 'konflik sinkronisasi';

    protected static ?string $pluralModelLabel = 'konflik sinkronisasi';

    protected static string|UnitEnum|null $navigationGroup = 'Lapangan & Progres';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 4;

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

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('client_uuid')
                    ->label('Client UUID')
                    ->placeholder('-'),
                TextEntry::make('reason_code')
                    ->label('Kode alasan')
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        FieldSyncConflict::STATUS_RESOLVED => 'success',
                        default => 'warning',
                    }),
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('actor.name')
                    ->label('Pengirim sinkron')
                    ->placeholder('-'),
                TextEntry::make('resolver.name')
                    ->label('Penyelesai')
                    ->placeholder('-'),
                TextEntry::make('resolved_at')
                    ->label('Diselesaikan pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('created_at')
                    ->label('Tercatat pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('payload')
                    ->label('Ringkasan payload (tanpa isi berkas)')
                    ->formatStateUsing(static function (mixed $state): string {
                        if (! is_array($state) || $state === []) {
                            return '-';
                        }

                        $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

                        return $encoded !== false ? $encoded : '-';
                    })
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('client_uuid')
                    ->label('Client UUID')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('reason_code')
                    ->label('Kode alasan')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        FieldSyncConflict::STATUS_RESOLVED => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('actor.name')
                    ->label('Pengirim')
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->label('Tercatat pada')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                //
            ])
            ->actions([
                ViewAction::make(),
                static::resolveAction(),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * Aksi resolve bersama untuk tabel dan halaman view:
     * hanya konflik Open oleh aktor yang boleh update record
     * (policy strict + proyek bukan Closed); service memeriksa
     * ulang scope dan status Open.
     */
    public static function resolveAction(): Action
    {
        return Action::make('resolve')
            ->label('Tandai selesai')
            ->color('success')
            ->requiresConfirmation()
            ->visible(static function (FieldSyncConflict $record): bool {
                $user = auth()->user();

                return $record->status === FieldSyncConflict::STATUS_OPEN
                    && $user instanceof User
                    && $user->can('update', $record);
            })
            ->action(static function (FieldSyncConflict $record): void {
                $actor = auth()->user();

                if (! $actor instanceof User || ! $actor->can('update', $record)) {
                    abort(403);
                }

                static::runResolve(
                    static fn (): FieldSyncConflict => app(FieldSyncService::class)
                        ->resolveConflict((int) $record->getKey(), $actor),
                );
            });
    }

    public static function canCreate(): bool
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
            'index' => ListFieldSyncConflicts::route('/'),
            'view' => ViewFieldSyncConflict::route('/{record}'),
        ];
    }

    private static function runResolve(callable $transition): void
    {
        try {
            $transition();
            Notification::make()
                ->title('Konflik sinkronisasi berhasil ditandai selesai.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (DomainException $e) {
            Notification::make()
                ->title($e->getMessage() === 'SYNC_CONFLICT_NOT_OPEN'
                    ? 'Konflik sudah tidak Open.'
                    : 'Resolve konflik ditolak oleh service sinkronisasi.')
                ->danger()
                ->send();
        }
    }
}
