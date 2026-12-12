<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\ListPayables;
use App\Domains\Procurement\Filament\Resources\Pages\ViewPayable;
use App\Domains\Procurement\Models\Payable;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Resource hutang: daftar/view saja sebagai proyeksi baca atas
 * Payable yang lahir dari transaksi confirm penerimaan
 * supplier dan sertifikasi subkon (PayableService). Nominal
 * adalah turunan `computedAmount()` (tanpa kolom tersimpan);
 * tidak ada halaman create/edit dan tidak ada aksi
 * edit/delete/approve — pelunasan adalah Tahap 7.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau baris
 * level company (branch null).
 */
class PayableResource extends Resource
{
    protected static ?string $model = Payable::class;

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
        // Hutang tidak dibuat/diubah lewat form UI (list/view
        // saja); form kosong dipertahankan agar kontrak resource
        // Filament tetap utuh tanpa permukaan tulis.
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('purchaseOrder.number')
                    ->label('Nomor PO')
                    ->placeholder('-'),
                TextEntry::make('purchase_order_line_id')
                    ->label('Baris PO')
                    ->placeholder('-'),
                TextEntry::make('goods_receipt_line_id')
                    ->label('Baris penerimaan')
                    ->placeholder('Sertifikasi subkon'),
                TextEntry::make('supplier.code')
                    ->label('Supplier')
                    ->placeholder('-'),
                TextEntry::make('subcontractor.code')
                    ->label('Subkontraktor')
                    ->placeholder('-'),
                TextEntry::make('rabItem.code')
                    ->label('Item RAB')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Payable::STATUS_OPEN => 'warning',
                        default => 'gray',
                    }),
                TextEntry::make('quantity')
                    ->label('Kuantitas')
                    ->numeric(4),
                TextEntry::make('unit_price')
                    ->label('Harga satuan')
                    ->numeric(2),
                TextEntry::make('computed_amount')
                    ->label('Nominal (turunan)')
                    ->state(static fn (Payable $record): string => $record->computedAmount())
                    ->numeric(2),
                TextEntry::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextEntry::make('payable_date')
                    ->label('Tanggal hutang')
                    ->date()
                    ->placeholder('-'),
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
                    ->searchable(),
                TextColumn::make('purchaseOrder.number')
                    ->label('PO')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('supplier.code')
                    ->label('Supplier')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('subcontractor.code')
                    ->label('Subkon')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('quantity')
                    ->label('Qty')
                    ->numeric(4),
                TextColumn::make('unit_price')
                    ->label('Harga satuan')
                    ->numeric(2),
                TextColumn::make('computed_amount')
                    ->label('Nominal')
                    ->state(static fn (Payable $record): string => $record->computedAmount())
                    ->numeric(2),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('payable_date')
                    ->label('Tanggal hutang')
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Payable::STATUS_OPEN => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                //
            ])
            ->actions([
                ViewAction::make(),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function canCreate(): bool
    {
        // Hutang tidak dibuat dari UI: hanya lahir dari transaksi
        // confirm penerimaan dan sertifikasi subkon.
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

    public static function canUpdate(Model $record): bool
    {
        // Hutang tidak diubah dari UI pada tahap ini.
        return false;
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPayables::route('/'),
            'view' => ViewPayable::route('/{record}'),
        ];
    }
}
