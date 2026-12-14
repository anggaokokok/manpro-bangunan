<?php

namespace App\Domains\Platform\Numbering\Filament\Resources;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\CreateDocumentNumberTemplate;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\EditDocumentNumberTemplate;
use App\Domains\Platform\Numbering\Filament\Resources\Pages\ListDocumentNumberTemplates;
use App\Domains\Platform\Numbering\Models\DocumentNumberTemplate;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class DocumentNumberTemplateResource extends Resource
{
    protected static ?string $model = DocumentNumberTemplate::class;

    protected static string|UnitEnum|null $navigationGroup = 'Platform & Sistem';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    protected static ?int $navigationSort = 9;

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

    /**
     * Paksa company_id mengikuti company aktor terikat, apa pun isi form
     * yang disubmit. Template global (company_id null) hanya boleh dibuat
     * aktor platform (company_id null); tanpa pemaksaan ini Direksi
     * terikat dapat mengosongkan company lewat create/edit dan template
     * buatannya memengaruhi company lain — bertentangan dengan withinScope
     * policy bahwa baris global hanya untuk platform.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forceCompanyForBoundActor(array $data, User $actor): array
    {
        if ($actor->company_id !== null) {
            $data['company_id'] = (int) $actor->company_id;
        }

        return $data;
    }

    public static function form(Schema $schema): Schema
    {
        $actor = auth()->user();
        $isBoundActor = $actor instanceof User && $actor->company_id !== null;

        $companySelect = Select::make('company_id')
            ->relationship('company', 'name', function (Builder $query): Builder {
                $actor = auth()->user();

                if ($actor instanceof User && $actor->company_id !== null) {
                    $query->whereKey((int) $actor->company_id);
                }

                return $query;
            })
            ->searchable()
            ->preload();

        if ($isBoundActor) {
            // Sengaja tanpa required(): field disabled tidak ikut validasi/
            // dehidrasi, dan nilai validnya dipaksakan mutateFormData* di
            // halaman create/edit — bukan mengandalkan isi form semata.
            $companySelect
                ->default((int) $actor->company_id)
                ->disabled()
                ->helperText('Otomatis mengikuti company Anda; hanya platform yang dapat membuat template global.');
        } else {
            $companySelect
                ->nullable()
                ->helperText('Kosong = template global untuk semua company.');
        }

        return $schema
            ->components([
                $companySelect,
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
                    ->maxLength(255)
                    // Paket D3: template tanpa {SEQ} ditolak di form
                    // (validation error), bukan fail-closed QueryException
                    // saat nomor dibangun service. Closure luar adalah
                    // pola rule Filament (mengembalikan closure rule
                    // Laravel dalam), sama seperti rule distinct bawaan.
                    ->rule(static fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail): void {
                        if (! is_string($value) || ! str_contains($value, '{SEQ}')) {
                            $fail('Template nomor dokumen wajib memuat placeholder {SEQ}.');
                        }
                    }),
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
