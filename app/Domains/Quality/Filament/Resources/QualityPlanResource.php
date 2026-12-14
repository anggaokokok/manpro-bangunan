<?php

namespace App\Domains\Quality\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\Pages\CreateQualityPlan;
use App\Domains\Quality\Filament\Resources\Pages\EditQualityPlan;
use App\Domains\Quality\Filament\Resources\Pages\ListQualityPlans;
use App\Domains\Quality\Filament\Resources\Pages\ViewQualityPlan;
use App\Domains\Quality\Models\QualityPlan;
use BackedEnum;
use DomainException;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
 * Resource rencana mutu proyek: dokumen rencana level proyek
 * dengan RabItem opsional, tanpa status dan tanpa efek gate.
 * Pembuatan berjalan lewat CreateQualityPlan yang memanggil
 * QualityPlanService::create; halaman edit memanggil update
 * pada service yang sama. Form tidak pernah menulis model
 * langsung.
 *
 * Pilihan proyek mengecualikan proyek Closed dalam scope lenient
 * aktor; pilihan RabItem adalah item proyek terpilih tanpa
 * trashed (status revisi tidak diperiksa — rencana boleh disusun
 * sebelum revisi approved). Service tetap memeriksa ulang
 * scope strict + Closed + kecocokan item sebelum tulis apa pun.
 *
 * Tidak ada aksi generik delete: koreksi rencana lewat update.
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau baris
 * level company (branch null). Jalur tulis strict di
 * service/policy.
 */
class QualityPlanResource extends Resource
{
    protected static ?string $model = QualityPlan::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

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
     * Petakan kode exception domain QualityPlanService menjadi
     * error field form agar kegagalan bisnis tampil sebagai
     * validation error, bukan HTTP 500 (pola resource lain).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'project_id',
            'QUALITY_PLAN_RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            default => 'title',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Rencana mutu tidak dapat dibuat/diubah untuk proyek Closed.',
            'QUALITY_PLAN_RAB_ITEM_NOT_USABLE' => 'Item RAB tidak ditemukan, terarsip, atau bukan milik proyek terpilih.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data rencana mutu tidak valid.'],
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $projectScopeLookup = static function (Builder $query): Builder {
            // Opsi hanya proyek tidak Closed dalam scope lenient
            // aktor (company aktor wajib; aktor terikat cabang
            // hanya proyek cabangnya sendiri atau level company;
            // platform tanpa filter scope). Service tetap memeriksa
            // ulang scope strict + Closed sebelum tulis apa pun.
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
                    ->disabledOn('edit')
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang rencana mengikuti proyek; proyek tidak dapat diubah lewat edit.'),
                Select::make('rab_item_id')
                    ->label('Item RAB')
                    ->options(static function (Get $get): array {
                        return static::itemOptionsForProject($get('project_id'));
                    })
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Opsional: kosong berarti rencana level proyek. Hanya item proyek terpilih tanpa arsip; status revisi tidak diperiksa.'),
                TextInput::make('title')
                    ->label('Judul rencana mutu')
                    ->required()
                    ->maxLength(255),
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
                TextEntry::make('rabItem.code')
                    ->label('Item RAB')
                    ->placeholder('Level proyek'),
                TextEntry::make('title')
                    ->label('Judul rencana mutu')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('created_at')
                    ->label('Dibuat pada')
                    ->dateTime()
                    ->placeholder('-'),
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
                    ->sortable(),
                TextColumn::make('rabItem.code')
                    ->label('Item RAB')
                    ->placeholder('Level proyek')
                    ->searchable(),
                TextColumn::make('title')
                    ->label('Judul rencana mutu')
                    ->searchable()
                    ->sortable(),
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
                EditAction::make(),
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
            'index' => ListQualityPlans::route('/'),
            'create' => CreateQualityPlan::route('/create'),
            'view' => ViewQualityPlan::route('/{record}'),
            'edit' => EditQualityPlan::route('/{record}/edit'),
        ];
    }

    /**
     * Opsi RabItem tanpa trashed milik proyek terpilih. Service
     * tetap memeriksa ulang usability item + proyek sama sebelum
     * tulis apa pun.
     *
     * @return array<int, string>
     */
    private static function itemOptionsForProject(mixed $projectId): array
    {
        if (! is_numeric($projectId) || (int) $projectId <= 0) {
            return [];
        }

        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $projectId)
            ->orderBy('code')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (RabItem $item): array => [
                (int) $item->id => trim((string) $item->code).' — '.trim((string) $item->name),
            ])
            ->all();
    }
}
