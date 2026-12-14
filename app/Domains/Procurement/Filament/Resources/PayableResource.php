<?php

namespace App\Domains\Procurement\Filament\Resources;

use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\Pages\ListPayables;
use App\Domains\Procurement\Filament\Resources\Pages\ViewPayable;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Reports\Exports\PayableExport;
use App\Domains\Reports\Services\ReportExportService;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use UnitEnum;

/**
 * Resource hutang: daftar/view sebagai proyeksi baca atas
 * Payable yang lahir dari transaksi confirm penerimaan
 * supplier dan sertifikasi subkon (PayableService), dengan
 * aksi bayar `pay` (Task 5) pada tabel daftar dan halaman
 * view untuk payable Open|PartiallyPaid oleh pemegang
 * permission `finance.financial-transactions.create` —
 * memanggil FinancialTransactionService::payPayable yang
 * memeriksa ulang scope strict/status/periode/plafon.
 * Nominal adalah turunan `computedAmount()` (tanpa kolom
 * tersimpan); tidak ada halaman create/edit dan tidak ada
 * aksi edit/delete/approve generik.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau baris
 * level company (branch null).
 * Aksi header `ekspor_excel`/`ekspor_pdf` (Task 4 Tahap 8)
 * mengunduh register hutang dari ReportExportService,
 * digerbang reports.exports.create; tidak pernah menulis.
 */
class PayableResource extends Resource
{
    protected static ?string $model = Payable::class;

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?int $navigationSort = 1;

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
                        Payable::STATUS_OPEN, Payable::STATUS_PARTIALLY_PAID => 'warning',
                        Payable::STATUS_PAID => 'success',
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
                        Payable::STATUS_OPEN, Payable::STATUS_PARTIALLY_PAID => 'warning',
                        Payable::STATUS_PAID => 'success',
                        default => 'gray',
                    }),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                // Ekspor adalah baca turunan: digerbang
                // reports.exports.create (bukan permission update
                // resource); baris service tetap scope baca
                // lenient aktor dan tidak pernah menulis model.
                Action::make('ekspor_excel')
                    ->label('Ekspor Excel')
                    ->visible(static function (): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('reports.exports.create');
                    })
                    ->action(static function (): mixed {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('reports.exports.create')) {
                            abort(403);
                        }

                        $rows = app(ReportExportService::class)->payableRows($actor);

                        return Excel::download(
                            new PayableExport(collect($rows)),
                            'hutang-'.now()->format('Ymd').'.xlsx',
                        );
                    }),
                Action::make('ekspor_pdf')
                    ->label('Ekspor PDF')
                    ->visible(static function (): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('reports.exports.create');
                    })
                    ->action(static function (): mixed {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('reports.exports.create')) {
                            abort(403);
                        }

                        $rows = app(ReportExportService::class)->payableRows($actor);
                        $pdf = app(ReportExportService::class)->pdfForRows('Register Hutang', $rows);

                        return response()->streamDownload(
                            static function () use ($pdf): void {
                                echo $pdf;
                            },
                            'hutang-'.now()->format('Ymd').'.pdf',
                            ['Content-Type' => 'application/pdf'],
                        );
                    }),
            ])
            ->actions([
                ViewAction::make(),
                Action::make('pay')
                    ->label('Bayar hutang')
                    ->color('success')
                    ->form(static::payFormComponents())
                    ->visible(static fn (Payable $record): bool => PayableResource::canPay($record))
                    ->action(static function (Payable $record, array $data): void {
                        PayableResource::runPay($record, $data);
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * Komponen form aksi bayar (dipakai aksi tabel `pay` dan
     * aksi header halaman view): tanggal, nominal, mata uang
     * opsional (kosong = mata uang payable), referensi, catatan.
     *
     * @return list<DatePicker|TextInput|Textarea>
     */
    public static function payFormComponents(): array
    {
        return [
            DatePicker::make('transaction_date')
                ->label('Tanggal pembayaran')
                ->required()
                ->helperText('Format Y-m-d.'),
            TextInput::make('amount')
                ->label('Nominal pembayaran')
                ->required()
                ->helperText('Angka desimal > 0 maksimal 2 digit desimal, dalam mata uang pembayaran.'),
            TextInput::make('currency_code')
                ->label('Mata uang pembayaran')
                ->nullable()
                ->maxLength(255)
                ->helperText('Kosong mengikuti mata uang hutang.'),
            TextInput::make('reference')
                ->label('Referensi transfer')
                ->nullable()
                ->maxLength(255),
            Textarea::make('notes')
                ->label('Catatan')
                ->nullable()
                ->columnSpanFull(),
        ];
    }

    /**
     * Gerbang tampil aksi bayar: payable Open|PartiallyPaid
     * dan aktor memegang permission buat transaksi kas;
     * service memeriksa ulang scope strict/status/periode/
     * plafon sebelum tulis (pola aksi terima termin Task 4).
     */
    public static function canPay(Payable $record): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && in_array($record->status, [Payable::STATUS_OPEN, Payable::STATUS_PARTIALLY_PAID], true)
            && $user->can('finance.financial-transactions.create');
    }

    /**
     * Jalankan aksi bayar tabel/view dan laporkan hasilnya
     * sebagai notifikasi (pola InvoiceResource::receivePayment).
     *
     * @param  array<string, mixed>  $data
     */
    public static function runPay(Payable $record, array $data): void
    {
        $actor = auth()->user();

        // Gerbang aksi bayar: permission buat transaksi kas;
        // service memeriksa ulang scope/Closed/status/periode/
        // plafon sebelum tulis kas dan transisi status.
        if (! $actor instanceof User || ! static::canPay($record)) {
            abort(403);
        }

        try {
            app(FinancialTransactionService::class)->payPayable([
                'payable_id' => (int) $record->getKey(),
                'transaction_date' => static::normalizeFormDate($data['transaction_date'] ?? null),
                'amount' => $data['amount'] ?? null,
                'currency_code' => $data['currency_code'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);

            Notification::make()
                ->title('Pembayaran hutang berhasil dicatat.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data pembayaran hutang tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(static::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Hutang tidak ditemukan.')
                ->danger()
                ->send();
        }
    }

    /**
     * Judul notifikasi aksi bayar untuk kode exception domain
     * service kas (pola InvoiceResource::domainExceptionTitle).
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; hutang tidak dapat dibayar.',
            'PAYABLE_ALREADY_PAID' => 'Hutang sudah lunas.',
            'FINANCE_ALLOCATION_EXCEEDS_REMAINING' => 'Nominal pembayaran melampaui sisa hutang.',
            'EXCHANGE_RATE_NOT_FOUND' => 'Kurs mata uang pembayaran terhadap mata uang proyek tidak ditemukan.',
            'PERIOD_CLOSED' => 'Periode tanggal pembayaran sudah Closed.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal pembayaran belum terdefinisi.',
            default => 'Data pembayaran hutang tidak valid.',
        };
    }

    /**
     * Normalisasi nilai tanggal form (DatePicker dapat
     * menyajikan string Y-m-d maupun instance DateTime)
     * menjadi string Y-m-d untuk service; kosong menjadi null.
     */
    public static function normalizeFormDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === null || $value === '') {
            return null;
        }

        return trim((string) $value);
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
        // Hutang tidak diedit lewat form UI; transisi status
        // pembayaran berjalan lewat aksi bayar ke service kas,
        // bukan ability update record ini.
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
