<?php

namespace App\Domains\Platform\Numbering\Filament\Resources;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\CreateDocumentNumberTemplate;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\EditDocumentNumberTemplate;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\ListDocumentNumberTemplates;
use App\Domains\Platform\Numbering\Models\DocumentNumberTemplate;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DocumentNumberTemplateResource extends Resource
{
    protected static ?string $model = DocumentNumberTemplate::class;

    /**
     * Daftar mengikuti predikat scope yang sama dengan
     * DocumentNumberTemplatePolicy: aktor terikat hanya melihat baris
     * company-nya (branch_id null selalu terlihat; branch terikat lain
     * hanya branch yang sama), baris global company_id null hanya untuk
     * aktor platform.
     */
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
                Select::make('company_id')
                    ->relationship('company', 'name', function (Builder $query): Builder {
                        $actor = auth()->user();

                        if ($actor instanceof User && $actor->company_id !== null) {
                            $query->whereKey((int) $actor->company_id);
                        }

                        return $query;
                    })
                    ->nullable()
                    ->helperText('Kosong = template global untuk semua company.')
                    ->searchable()
                    ->preload(),
                Select::make('branch_id')
                    ->relationship('branch', 'code', function (Builder $query): Builder {
                        $actor = auth()->user();

                        if ($actor instanceof User && $actor->company_id !== null) {
                            $query->where('company_id', (int) $actor->company_id);

                            if ($actor->branch_id !== null) {
                                $query->whereKey((int) $actor->branch_id);
                            }
                        }

                        return $query;
                    })
                    ->nullable()
                    ->helperText('Kosong = berlaku untuk semua cabang pada company terpilih.')
                    ->searchable()
                    ->preload(),
                TextInput::make('project_code')
                    ->nullable()
                    ->helperText('Kosong = berlaku untuk semua proyek.')
                    ->maxLength(255),
                TextInput::make('document_type')
                    ->required()
                    ->helperText('Dinormalisasi huruf besar, misalnya INV, BA, ATT.')
                    ->maxLength(255),
                TextInput::make('template')
                    ->required()
                    ->helperText('Placeholder: {COMPANY} {BRANCH} {PROJECT} {TYPE} {YEAR} {SEQ}.')
                    ->maxLength(255),
                Toggle::make('is_default')
                    ->default(true)
                    ->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('Company')
                    ->placeholder('Global')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Semua cabang')
                    ->searchable(),
                TextColumn::make('project_code')
                    ->label('Project')
                    ->placeholder('Semua proyek')
                    ->searchable(),
                TextColumn::make('document_type')
                    ->searchable(),
                TextColumn::make('template')
                    ->searchable(),
                IconColumn::make('is_default')
                    ->boolean(),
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
                EditAction::make(),
                DeleteAction::make(),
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
            'index' => ListDocumentNumberTemplates::route('/'),
            'create' => CreateDocumentNumberTemplate::route('/create'),
            'edit' => EditDocumentNumberTemplate::route('/{record}/edit'),
        ];
    }
}
