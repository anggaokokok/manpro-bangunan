<?php

namespace App\Domains\Platform\Audit\Filament\Resources;

use App\Domains\Platform\Audit\Filament\Resources\Pages\ListAuditLogs;
use App\Domains\Platform\Audit\Filament\Resources\Pages\ViewAuditLog;
use App\Domains\Platform\Audit\Models\AuditLog;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Resource view-only: AuditLog append-only sehingga tidak ada jalur
 * create/edit/delete dari panel (dan policy memang tidak mendefinisikan
 * ability tersebut). Form hanya dipakai sebagai tampilan detail dan semua
 * field dinonaktifkan.
 */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('auditable_type')
                    ->disabled(),
                TextInput::make('auditable_id')
                    ->numeric()
                    ->disabled(),
                TextInput::make('event')
                    ->disabled(),
                TextInput::make('actor.name')
                    ->label('Actor')
                    ->disabled(),
                Textarea::make('before')
                    ->formatStateUsing(static fn (mixed $state): string => $state === null ? '' : (string) json_encode($state, JSON_PRETTY_PRINT))
                    ->rows(8)
                    ->disabled(),
                Textarea::make('after')
                    ->formatStateUsing(static fn (mixed $state): string => $state === null ? '' : (string) json_encode($state, JSON_PRETTY_PRINT))
                    ->rows(8)
                    ->disabled(),
                Textarea::make('context')
                    ->formatStateUsing(static fn (mixed $state): string => $state === null ? '' : (string) json_encode($state, JSON_PRETTY_PRINT))
                    ->rows(4)
                    ->disabled(),
                TextInput::make('created_at')
                    ->disabled(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('auditable_type')
                    ->searchable(),
                TextColumn::make('auditable_id')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('event')
                    ->searchable(),
                TextColumn::make('actor.name')
                    ->label('Actor'),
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
            'index' => ListAuditLogs::route('/'),
            'view' => ViewAuditLog::route('/{record}'),
        ];
    }
}
