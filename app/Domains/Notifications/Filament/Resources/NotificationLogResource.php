<?php

namespace App\Domains\Notifications\Filament\Resources;

use App\Domains\Master\Models\User;
use App\Domains\Notifications\Filament\Resources\Pages\ListNotificationLogs;
use App\Domains\Notifications\Filament\Resources\Pages\ViewNotificationLog;
use App\Domains\Notifications\Models\NotificationLog;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Resource read-only (list + view): NotificationLog hanya lahir
 * lewat NotificationDispatcher, tidak ada halaman create/edit dan
 * tidak ada aksi tulis. Daftar mengikuti predikat baca lenient
 * yang sama dengan NotificationLogPolicy::view: aktor terikat
 * hanya melihat baris company-nya (branch_id null selalu terlihat;
 * branch terikat lain hanya branch yang sama), aktor platform
 * tanpa filter company.
 */
class NotificationLogResource extends Resource
{
    protected static ?string $model = NotificationLog::class;

    protected static string|UnitEnum|null $navigationGroup = 'Platform & Sistem';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?int $navigationSort = 11;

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
        return $schema
            ->components([
                TextInput::make('channel')
                    ->disabled(),
                TextInput::make('type')
                    ->disabled(),
                TextInput::make('subject_type')
                    ->disabled(),
                TextInput::make('subject_id')
                    ->numeric()
                    ->disabled(),
                TextInput::make('recipient')
                    ->disabled(),
                Textarea::make('payload')
                    ->formatStateUsing(static fn (mixed $state): string => $state === null ? '' : (string) json_encode($state, JSON_PRETTY_PRINT))
                    ->rows(6)
                    ->disabled(),
                TextInput::make('status')
                    ->disabled(),
                Textarea::make('error_message')
                    ->rows(3)
                    ->disabled(),
                TextInput::make('actor.name')
                    ->label('Actor')
                    ->disabled(),
                TextInput::make('sent_at')
                    ->disabled(),
                TextInput::make('created_at')
                    ->disabled(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('type')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('channel')
                    ->searchable(),
                TextColumn::make('recipient')
                    ->searchable(),
                TextColumn::make('status')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('sent_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->actions([
                ViewAction::make(),
            ])
            ->bulkActions([
                //
            ])
            ->defaultSort('created_at', 'desc');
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
            'index' => ListNotificationLogs::route('/'),
            'view' => ViewNotificationLog::route('/{record}'),
        ];
    }
}
