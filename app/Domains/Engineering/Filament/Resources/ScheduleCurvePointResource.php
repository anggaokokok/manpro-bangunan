<?php

namespace App\Domains\Engineering\Filament\Resources;

use App\Domains\Engineering\Filament\Resources\Pages\ListScheduleCurvePoints;
use App\Domains\Engineering\Filament\Resources\Pages\ViewScheduleCurvePoint;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Master\Models\User;
use BackedEnum;
use Filament\Actions\ViewAction;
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
 * Resource kurva-S rencana: view-only (list + view, tanpa
 * create/edit/delete action) digerbang
 * engineering.schedule-curves.view lewat ScheduleCurvePointPolicy.
 * Titik kurva adalah snapshot per RabRevision yang hanya ditulis
 * aksi generate_curve pada RabRevisionResource (lewat
 * ScheduleCurveService::generateForRevision); form hanya dipakai
 * sebagai tampilan detail dan semua field dinonaktifkan (pola
 * AuditLogResource).
 *
 * Daftar mengikuti semantik baca lenient entitas baru Tahap 2
 * (pola ProjectResource): aktor platform tanpa filter; aktor
 * terikat hanya company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company.
 */
class ScheduleCurvePointResource extends Resource
{
    protected static ?string $model = ScheduleCurvePoint::class;

    protected static string|UnitEnum|null $navigationGroup = 'Engineering — RAB, Jadwal & Gambar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static ?int $navigationSort = 7;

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
                TextInput::make('project.code')
                    ->label('Proyek')
                    ->disabled(),
                TextInput::make('rab_revision_id')
                    ->label('Revisi RAB')
                    ->numeric()
                    ->disabled(),
                TextInput::make('curve_date')
                    ->label('Tanggal')
                    ->disabled(),
                TextInput::make('daily_weight_percent')
                    ->label('Bobot harian (%)')
                    ->numeric()
                    ->disabled(),
                TextInput::make('cumulative_weight_percent')
                    ->label('Bobot kumulatif (%)')
                    ->numeric()
                    ->disabled(),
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
                TextColumn::make('rabRevision.revision_number')
                    ->label('Revisi ke-')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('curve_date')
                    ->label('Tanggal')
                    ->date('Y-m-d')
                    ->sortable(),
                TextColumn::make('daily_weight_percent')
                    ->label('Bobot harian (%)')
                    ->numeric(6)
                    ->sortable(),
                TextColumn::make('cumulative_weight_percent')
                    ->label('Bobot kumulatif (%)')
                    ->numeric(6)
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
            ->defaultSort('curve_date')
            ->paginationPageOptions([25, 50, 100])
            ->defaultPaginationPageOption(25);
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
            'index' => ListScheduleCurvePoints::route('/'),
            'view' => ViewScheduleCurvePoint::route('/{record}'),
        ];
    }
}
