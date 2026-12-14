<?php

namespace App\Domains\Finance\Filament\Resources;

use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Finance\Filament\Resources\Pages\CreateInvoice;
use App\Domains\Finance\Filament\Resources\Pages\EditInvoice;
use App\Domains\Finance\Filament\Resources\Pages\ListInvoices;
use App\Domains\Finance\Filament\Resources\Pages\ViewInvoice;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Policies\ApprovalRequestPolicy;
use App\Domains\Reports\Exports\InvoiceExport;
use App\Domains\Reports\Services\ReportExportService;
use BackedEnum;
use DateTimeInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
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
 * Resource termin (invoice): create Draft dari opname Approved
 * lewat CreateInvoice yang memanggil
 * InvoiceService::createDraft (select opname hanya Approved
 * se-scope strict aktor; nominal tidak diisi form, diturunkan
 * service), halaman edit hanya untuk Draft memanggil
 * updateDraft, dan halaman view dengan aksi lampirkan berkas
 * gate (dua tipe), ubah info faktur pajak, dan cancel draft.
 * Tidak ada aksi hapus generik; submit approval bernomor
 * (Task 3) adalah aksi tabel `submit` di daftar ini dan aksi
 * header di halaman view-nya; penerimaan termin (Task 4)
 * adalah aksi tabel `receivePayment` di daftar ini untuk
 * invoice Approved, memanggil
 * FinancialTransactionService::receiveInvoicePayment.
 *
 * Daftar mengikuti semantik baca lenient entitas baru: aktor
 * platform tanpa filter; aktor terikat hanya company-nya, dan
 * bila terikat cabang hanya baris branch-nya sendiri atau baris
 * level company (branch null). Jalur tulis strict di service.
 * Aksi header `ekspor_excel`/`ekspor_pdf` (Task 4 Tahap 8)
 * mengunduh register termin dari ReportExportService,
 * digerbang reports.exports.create; tidak pernah menulis.
 */
class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'number';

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
     * Petakan kode exception domain InvoiceService menjadi error
     * field form agar kegagalan bisnis tampil sebagai validation
     * error, bukan HTTP 500 (pola FinancialTransactionResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'INVOICE_NOT_DRAFT' => 'invoice_date',
            default => 'opname_period_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Termin tidak dapat dibuat untuk proyek Closed.',
            'INVOICE_OPNAME_NOT_APPROVED' => 'Opname pemicu harus berstatus Approved.',
            'INVOICE_CONTRACT_REQUIRED' => 'Proyek opname pemicu belum memiliki kontrak.',
            'INVOICE_NO_ELIGIBLE_PROGRESS' => 'Tidak ada progres Approved yang dapat ditagih pada opname pemicu ini.',
            'INVOICE_GROSS_EXCEEDS_ELIGIBLE' => 'Gross termin melampaui progres Approved yang masih dapat ditagih.',
            'INVOICE_EXCEEDS_CONTRACT_VALUE' => 'Gross termin melampaui sisa nilai kontrak saat ini.',
            'INVOICE_NOT_DRAFT' => 'Hanya Draft termin yang dapat diubah.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data termin tidak valid.'],
        ]);
    }

    /**
     * Judul notifikasi aksi view untuk kode exception domain
     * InvoiceService (pola MaterialApprovalResource).
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; berkas tidak dapat diubah.',
            'INVOICE_NOT_ATTACHABLE' => 'Invoice tidak dapat dilampiri berkas pada status ini.',
            'INVOICE_NOT_EDITABLE' => 'Info faktur pajak invoice tidak dapat diubah pada status ini.',
            'INVOICE_NOT_DRAFT' => 'Hanya Draft termin yang dapat dibatalkan.',
            'INVOICE_NOT_SUBMITTABLE' => 'Invoice hanya dapat diajukan dari Draft atau Rejected.',
            'INVOICE_NOT_SUBMITTED' => 'Invoice tidak sedang Submitted.',
            'INVOICE_OPNAME_NOT_APPROVED' => 'Opname pemicu harus berstatus Approved.',
            'INVOICE_GROSS_EXCEEDS_ELIGIBLE' => 'Gross termin melampaui progres Approved yang masih dapat ditagih.',
            'INVOICE_EXCEEDS_CONTRACT_VALUE' => 'Gross termin melampaui sisa nilai kontrak saat ini.',
            'PERIOD_CLOSED' => 'Periode tanggal invoice sudah Closed.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal invoice belum terdefinisi.',
            'APPROVAL_CHAIN_NOT_CONFIGURED' => 'Rantai approval invoice belum dikonfigurasi.',
            'APPROVAL_ALREADY_PENDING' => 'Pengajuan approval invoice sudah berjalan.',
            'INVOICE_NOT_PAYABLE' => 'Invoice hanya dapat menerima pembayaran pada status Approved.',
            'FINANCE_ALLOCATION_EXCEEDS_REMAINING' => 'Nominal penerimaan melampaui sisa tagihan invoice.',
            'EXCHANGE_RATE_NOT_FOUND' => 'Kurs mata uang penerimaan terhadap mata uang proyek tidak ditemukan.',
            default => 'Data termin tidak valid.',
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

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('opname_period_id')
                    ->label('Opname pemicu (Approved)')
                    ->options(static fn (): array => self::approvedOpnameOptions())
                    ->visibleOn('create')
                    ->required()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya opname Approved dalam scope strict Anda. Nominal termin diturunkan service dari progres Approved kumulatif.'),
                DatePicker::make('invoice_date')
                    ->label('Tanggal invoice')
                    ->required()
                    ->helperText('Format Y-m-d.'),
                TextInput::make('tax_invoice_number')
                    ->label('Nomor faktur pajak')
                    ->nullable()
                    ->maxLength(255),
                DatePicker::make('tax_invoice_date')
                    ->label('Tanggal faktur pajak')
                    ->nullable()
                    ->helperText('Format Y-m-d; kosong menjadi null.'),
                Textarea::make('notes')
                    ->label('Catatan')
                    ->nullable()
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('number')
                    ->label('Nomor invoice')
                    ->placeholder('—'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Invoice::STATUS_SUBMITTED => 'warning',
                        Invoice::STATUS_APPROVED, Invoice::STATUS_PAID => 'success',
                        Invoice::STATUS_REJECTED => 'danger',
                        Invoice::STATUS_CANCELLED => 'gray',
                        default => 'primary',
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
                TextEntry::make('contract.number')
                    ->label('Kontrak (snapshot)')
                    ->placeholder('-'),
                TextEntry::make('opnamePeriod.number')
                    ->label('Opname pemicu')
                    ->placeholder('-'),
                TextEntry::make('invoice_date')
                    ->label('Tanggal invoice')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextEntry::make('retention_percent_snapshot')
                    ->label('Retensi % (snapshot)')
                    ->numeric(2),
                TextEntry::make('contract_current_value_snapshot')
                    ->label('Nilai kontrak saat dibuat (snapshot)')
                    ->numeric(2),
                TextEntry::make('gross_amount')
                    ->label('Gross')
                    ->numeric(2),
                TextEntry::make('retention_amount')
                    ->label('Retensi')
                    ->numeric(2),
                TextEntry::make('net_amount')
                    ->label('Net (dibayar owner)')
                    ->numeric(2),
                TextEntry::make('tax_invoice_number')
                    ->label('Nomor faktur pajak')
                    ->placeholder('-'),
                TextEntry::make('tax_invoice_date')
                    ->label('Tanggal faktur pajak')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('submitter.name')
                    ->label('Diajukan oleh')
                    ->placeholder('-'),
                TextEntry::make('submitted_at')
                    ->label('Diajukan pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('approver.name')
                    ->label('Disetujui oleh')
                    ->placeholder('-'),
                TextEntry::make('approved_at')
                    ->label('Disetujui pada')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('rejection_reason')
                    ->label('Alasan penolakan')
                    ->placeholder('-'),
                TextEntry::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->columnSpanFull(),
                RepeatableEntry::make('lines')
                    ->label('Baris termin')
                    ->schema([
                        TextEntry::make('rabItem.code')
                            ->label('RabItem')
                            ->placeholder('-'),
                        TextEntry::make('cumulative_volume')
                            ->label('Volume kumulatif')
                            ->numeric(4),
                        TextEntry::make('unit_price')
                            ->label('Harga satuan (snapshot)')
                            ->numeric(2),
                        TextEntry::make('cumulative_amount')
                            ->label('Amount kumulatif')
                            ->numeric(2),
                        TextEntry::make('prior_gross_amount')
                            ->label('Gross termin sebelumnya')
                            ->numeric(2),
                        TextEntry::make('gross_amount')
                            ->label('Gross termin ini')
                            ->numeric(2),
                        TextEntry::make('retention_amount')
                            ->label('Retensi')
                            ->numeric(2),
                        TextEntry::make('net_amount')
                            ->label('Net')
                            ->numeric(2),
                    ])
                    ->columnSpanFull(),
                RepeatableEntry::make('gateDocuments')
                    ->label('Berkas gate termin')
                    ->schema([
                        TextEntry::make('type')
                            ->label('Tipe berkas')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('register_number')
                            ->label('Nomor register')
                            ->placeholder('-'),
                        TextEntry::make('original_name')
                            ->label('Nama file')
                            ->placeholder('-'),
                    ])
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
                TextColumn::make('number')
                    ->label('Nomor')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('invoice_date')
                    ->label('Tanggal invoice')
                    ->date()
                    ->sortable(),
                TextColumn::make('opnamePeriod.number')
                    ->label('Opname pemicu')
                    ->searchable(),
                TextColumn::make('gross_amount')
                    ->label('Gross')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('retention_amount')
                    ->label('Retensi')
                    ->numeric(2),
                TextColumn::make('net_amount')
                    ->label('Net')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        Invoice::STATUS_SUBMITTED => 'warning',
                        Invoice::STATUS_APPROVED, Invoice::STATUS_PAID => 'success',
                        Invoice::STATUS_REJECTED => 'danger',
                        Invoice::STATUS_CANCELLED => 'gray',
                        default => 'primary',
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

                        $rows = app(ReportExportService::class)->invoiceRows($actor);

                        return Excel::download(
                            new InvoiceExport(collect($rows)),
                            'termin-'.now()->format('Ymd').'.xlsx',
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

                        $rows = app(ReportExportService::class)->invoiceRows($actor);
                        $pdf = app(ReportExportService::class)->pdfForRows('Register Termin', $rows);

                        return response()->streamDownload(
                            static function () use ($pdf): void {
                                echo $pdf;
                            },
                            'termin-'.now()->format('Ymd').'.pdf',
                            ['Content-Type' => 'application/pdf'],
                        );
                    }),
            ])
            ->actions([
                ViewAction::make(),
                Action::make('submit')
                    ->label('Ajukan persetujuan termin')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(static function (Invoice $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && in_array($record->status, [Invoice::STATUS_DRAFT, Invoice::STATUS_REJECTED], true)
                            && $user->can('update', $record)
                            && app(ApprovalRequestPolicy::class)->submit($user, 'invoice');
                    })
                    ->action(static function (Invoice $record): void {
                        $actor = auth()->user();

                        // Gerbang aksi submit: boleh update record
                        // (strict + bukan Closed) DAN gerbang
                        // pengajuan approval umum subject_key
                        // `invoice`; service memeriksa ulang
                        // scope/Closed/status/opname/penjaga/
                        // periode/rantai sebelum nomor dialokasikan.
                        if (! $actor instanceof User
                            || ! $actor->can('update', $record)
                            || ! app(ApprovalRequestPolicy::class)->submit($actor, 'invoice')) {
                            abort(403);
                        }

                        try {
                            app(InvoiceService::class)->submitForApproval((int) $record->getKey(), $actor);

                            Notification::make()
                                ->title('Invoice berhasil diajukan untuk persetujuan.')
                                ->success()
                                ->send();
                        } catch (AuthorizationException) {
                            abort(403);
                        } catch (ValidationException) {
                            Notification::make()
                                ->title('Data termin tidak valid.')
                                ->danger()
                                ->send();
                        } catch (DomainException $e) {
                            Notification::make()
                                ->title(InvoiceResource::domainExceptionTitle($e))
                                ->danger()
                                ->send();
                        } catch (ModelNotFoundException) {
                            Notification::make()
                                ->title('Invoice termin tidak ditemukan.')
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('receivePayment')
                    ->label('Terima pembayaran termin')
                    ->form([
                        DatePicker::make('transaction_date')
                            ->label('Tanggal penerimaan')
                            ->required()
                            ->helperText('Format Y-m-d.'),
                        TextInput::make('amount')
                            ->label('Nominal penerimaan')
                            ->required()
                            ->helperText('Angka desimal > 0 maksimal 2 digit desimal, dalam mata uang penerimaan.'),
                        TextInput::make('currency_code')
                            ->label('Mata uang penerimaan')
                            ->nullable()
                            ->maxLength(255)
                            ->helperText('Kosong mengikuti mata uang invoice.'),
                        TextInput::make('reference')
                            ->label('Referensi transfer')
                            ->nullable()
                            ->maxLength(255),
                        Textarea::make('notes')
                            ->label('Catatan')
                            ->nullable()
                            ->columnSpanFull(),
                    ])
                    ->visible(static function (Invoice $record): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && $record->status === Invoice::STATUS_APPROVED
                            && $user->can('update', $record);
                    })
                    ->action(static function (Invoice $record, array $data): void {
                        $actor = auth()->user();

                        // Gerbang aksi penerimaan: boleh update
                        // record (strict + bukan Closed); service
                        // memeriksa ulang scope/Closed/status/
                        // periode/plafon sebelum tulis kas, lalu
                        // memicu transisi Paid tergate berkas.
                        if (! $actor instanceof User
                            || ! $actor->can('update', $record)) {
                            abort(403);
                        }

                        try {
                            app(FinancialTransactionService::class)->receiveInvoicePayment([
                                'invoice_id' => (int) $record->getKey(),
                                'transaction_date' => InvoiceResource::normalizeFormDate($data['transaction_date'] ?? null),
                                'amount' => $data['amount'] ?? null,
                                'currency_code' => $data['currency_code'] ?? null,
                                'reference' => $data['reference'] ?? null,
                                'notes' => $data['notes'] ?? null,
                            ], $actor);

                            Notification::make()
                                ->title('Penerimaan pembayaran termin berhasil dicatat.')
                                ->success()
                                ->send();
                        } catch (AuthorizationException) {
                            abort(403);
                        } catch (ValidationException) {
                            Notification::make()
                                ->title('Data penerimaan termin tidak valid.')
                                ->danger()
                                ->send();
                        } catch (DomainException $e) {
                            Notification::make()
                                ->title(InvoiceResource::domainExceptionTitle($e))
                                ->danger()
                                ->send();
                        } catch (ModelNotFoundException) {
                            Notification::make()
                                ->title('Invoice termin tidak ditemukan.')
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * Halaman edit hanya tersedia untuk Draft; service memeriksa
     * ulang status yang sama sebelum tulis.
     */
    public static function canUpdate(Model $record): bool
    {
        return $record instanceof Invoice
            && $record->status === Invoice::STATUS_DRAFT;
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
            'index' => ListInvoices::route('/'),
            'create' => CreateInvoice::route('/create'),
            'view' => ViewInvoice::route('/{record}'),
            'edit' => EditInvoice::route('/{record}/edit'),
        ];
    }

    /**
     * Opsi opname pemicu untuk form create: hanya opname Approved
     * se-scope strict aktor (platform tanpa filter; aktor
     * terikat cabang hanya opname cabang yang sama). Service
     * memeriksa ulang Approved + scope + Closed + kontrak
     * sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function approvedOpnameOptions(): array
    {
        $query = OpnamePeriod::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('status', OpnamePeriod::STATUS_APPROVED);

        $actor = auth()->user();

        if ($actor instanceof User && $actor->company_id !== null) {
            $query->where('company_id', (int) $actor->company_id);

            if ($actor->branch_id !== null) {
                $query->where('branch_id', (int) $actor->branch_id);
            }
        }

        return $query->orderBy('period_end')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (OpnamePeriod $opname): array => [
                (int) $opname->id => self::opnameOptionLabel($opname),
            ])
            ->all();
    }

    private static function opnameOptionLabel(OpnamePeriod $opname): string
    {
        $number = $opname->number !== null && trim((string) $opname->number) !== ''
            ? trim((string) $opname->number)
            : 'Opname #'.(int) $opname->id;
        $periodEnd = $opname->period_end instanceof DateTimeInterface
            ? $opname->period_end->format('Y-m-d')
            : trim((string) $opname->period_end);

        return $periodEnd !== '' ? $number.' (period_end '.$periodEnd.')' : $number;
    }
}
