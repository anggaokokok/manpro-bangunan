<?php

namespace App\Domains\Finance\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Finance\Filament\Resources\Pages\CreateFinancialTransaction;
use App\Domains\Finance\Filament\Resources\Pages\ListFinancialTransactions;
use App\Domains\Finance\Filament\Resources\Pages\ViewFinancialTransaction;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Master\Models\User;
use App\Domains\Notifications\Services\AccountingExportService;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Reports\Exports\FinancialTransactionExport;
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
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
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
 * Resource ledger kas: daftar/view baris kas dan halaman
 * create manual saja lewat CreateFinancialTransaction yang
 * memanggil FinancialTransactionService::createManual
 * (proyek mengecualikan Closed, kategori hanya manual,
 * RabItem hanya untuk direct_cost terfilter proyek, PO
 * terfilter proyek, amount teks desimal). Ledger
 * append-only: tidak ada halaman edit dan tidak ada aksi
 * hapus; alokasi termin/hutang/upah/retensi adalah aksi
 * domain pemiliknya pada task berikutnya, bukan form ini.
 *
 * Daftar mengikuti semantik baca lenient entitas baru:
 * aktor platform tanpa filter; aktor terikat hanya
 * company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch
 * null). Jalur tulis strict di service.
 * Aksi header `ekspor_excel`/`ekspor_pdf` (Task 4 Tahap 8)
 * mengunduh register kas dari ReportExportService,
 * digerbang reports.exports.create; tidak pernah menulis.
 * Aksi header `ekspor_jurnal_csv` (Task 6 Tahap 8)
 * mengunduh jurnal CSV akuntansi dari
 * AccountingExportService (proyeksi baca ledger, mapping
 * config/accounting.php, tanpa status posted baru),
 * digerbang notifications.accounting-exports.create.
 */
class FinancialTransactionResource extends Resource
{
    protected static ?string $model = FinancialTransaction::class;

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 2;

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
     * Petakan kode exception domain FinancialTransactionService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola
     * PayrollEntryResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'transaction_date',
            'EXCHANGE_RATE_NOT_FOUND' => 'currency_code',
            'FINANCE_RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            'FINANCE_PURCHASE_ORDER_NOT_USABLE' => 'purchase_order_id',
            default => 'project_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Kas manual tidak dapat dibuat untuk proyek Closed.',
            'PERIOD_CLOSED' => 'Periode tanggal transaksi sudah Closed; kas ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal transaksi belum terdefinisi; kas ditolak.',
            'EXCHANGE_RATE_NOT_FOUND' => 'Kurs mata uang transaksi ke mata uang proyek tidak ditemukan pada tanggal transaksi.',
            'FINANCE_RAB_ITEM_NOT_USABLE' => 'RabItem tidak dapat dipakai (terarsip atau berasal dari proyek lain).',
            'FINANCE_PURCHASE_ORDER_NOT_USABLE' => 'Purchase Order tidak dapat dipakai (terarsip atau berasal dari proyek lain).',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data kas manual tidak valid.'],
        ]);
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
        $isDirectCost = static fn (Get $get): bool => $get('category') === FinancialTransaction::CATEGORY_DIRECT_COST;

        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', static function (Builder $query): Builder {
                        // Opsi hanya proyek tidak Closed dalam scope
                        // lenient aktor (platform tanpa filter).
                        // Service tetap memeriksa ulang scope strict
                        // + Closed + periode sebelum tulis.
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
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->live()
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang kas mengikuti proyek.'),
                Select::make('category')
                    ->label('Kategori kas manual')
                    ->options([
                        FinancialTransaction::CATEGORY_DIRECT_COST => 'Biaya langsung (direct_cost)',
                        FinancialTransaction::CATEGORY_OVERHEAD => 'Overhead proyek (overhead)',
                        FinancialTransaction::CATEGORY_OTHER_INCOME => 'Pemasukan lain (other_income)',
                        FinancialTransaction::CATEGORY_OTHER_EXPENSE => 'Pengeluaran lain (other_expense)',
                    ])
                    ->required()
                    ->live()
                    ->helperText('Hanya kategori manual; other_income berarah masuk, sisanya keluar.'),
                DatePicker::make('transaction_date')
                    ->label('Tanggal transaksi')
                    ->required()
                    ->helperText('Format Y-m-d; periode tanggal ini wajib Open dan menjadi tanggal snapshot kurs.'),
                TextInput::make('amount')
                    ->label('Amount kas')
                    ->required()
                    ->helperText('Teks desimal tanpa tanda/eksponen, maksimal 2 digit desimal, lebih dari nol, dalam mata uang transaksi.'),
                TextInput::make('currency_code')
                    ->label('Mata uang transaksi')
                    ->nullable()
                    ->placeholder('Mata uang proyek')
                    ->helperText('Kosong mengikuti mata uang proyek (kurs 1.000000); lintas mata uang memakai snapshot kurs pada tanggal transaksi.'),
                Select::make('rab_item_id')
                    ->label('RabItem (direct_cost)')
                    ->visible($isDirectCost)
                    ->options(static fn (Get $get): array => self::rabItemOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya untuk direct_cost: RabItem proyek terpilih tanpa trashed. Overhead/other tidak memakai RabItem.'),
                Select::make('purchase_order_id')
                    ->label('Purchase Order (opsional)')
                    ->options(static fn (Get $get): array => self::purchaseOrderOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya PO proyek terpilih tanpa trashed.'),
                TextInput::make('counterparty_name')
                    ->label('Pihak lawan')
                    ->nullable()
                    ->maxLength(255),
                TextInput::make('reference')
                    ->label('Referensi bukti kas')
                    ->nullable()
                    ->maxLength(255),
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
                TextEntry::make('project.code')
                    ->label('Proyek')
                    ->placeholder('-'),
                TextEntry::make('company.name')
                    ->label('Company')
                    ->placeholder('-'),
                TextEntry::make('branch.code')
                    ->label('Branch')
                    ->placeholder('Level company'),
                TextEntry::make('direction')
                    ->label('Arah')
                    ->badge()
                    ->color(static fn (string $state): string => $state === FinancialTransaction::DIRECTION_IN ? 'success' : 'warning'),
                TextEntry::make('category')
                    ->label('Kategori')
                    ->placeholder('-'),
                TextEntry::make('transaction_date')
                    ->label('Tanggal transaksi')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('amount')
                    ->label('Amount')
                    ->numeric(2),
                TextEntry::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextEntry::make('exchange_rate_to_project')
                    ->label('Kurs ke mata uang proyek (snapshot)')
                    ->numeric(6),
                TextEntry::make('amount_project_currency')
                    ->label('Amount mata uang proyek')
                    ->numeric(2),
                TextEntry::make('allocation_amount')
                    ->label('Amount alokasi')
                    ->placeholder('-'),
                TextEntry::make('allocation_currency_code')
                    ->label('Mata uang alokasi')
                    ->placeholder('-'),
                TextEntry::make('rabItem.code')
                    ->label('RabItem')
                    ->placeholder('-'),
                TextEntry::make('purchaseOrder.number')
                    ->label('Purchase Order')
                    ->placeholder('-'),
                TextEntry::make('counterparty_name')
                    ->label('Pihak lawan')
                    ->placeholder('-'),
                TextEntry::make('reference')
                    ->label('Referensi')
                    ->placeholder('-'),
                TextEntry::make('recorder.name')
                    ->label('Dicatat oleh')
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
                TextColumn::make('project.code')
                    ->label('Proyek')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('transaction_date')
                    ->label('Tanggal')
                    ->date()
                    ->sortable(),
                TextColumn::make('direction')
                    ->label('Arah')
                    ->badge()
                    ->color(static fn (string $state): string => $state === FinancialTransaction::DIRECTION_IN ? 'success' : 'warning'),
                TextColumn::make('category')
                    ->label('Kategori')
                    ->searchable(),
                TextColumn::make('amount')
                    ->label('Amount')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('currency_code')
                    ->label('Mata uang'),
                TextColumn::make('amount_project_currency')
                    ->label('Amount (mata uang proyek)')
                    ->numeric(2)
                    ->sortable(),
                TextColumn::make('counterparty_name')
                    ->label('Pihak lawan')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('reference')
                    ->label('Referensi')
                    ->placeholder('-')
                    ->searchable(),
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

                        $rows = app(ReportExportService::class)->transactionRows($actor);

                        return Excel::download(
                            new FinancialTransactionExport(collect($rows)),
                            'kas-'.now()->format('Ymd').'.xlsx',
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

                        $rows = app(ReportExportService::class)->transactionRows($actor);
                        $pdf = app(ReportExportService::class)->pdfForRows('Register Kas', $rows);

                        return response()->streamDownload(
                            static function () use ($pdf): void {
                                echo $pdf;
                            },
                            'kas-'.now()->format('Ymd').'.pdf',
                            ['Content-Type' => 'application/pdf'],
                        );
                    }),
                // Ekspor jurnal adalah proyeksi baca: form
                // rentang tanggal wajib + proyek opsional
                // (opsi read-scope lenient aktor, termasuk
                // Closed), digerbang
                // notifications.accounting-exports.create;
                // service tetap memeriksa ulang scope baca
                // dan mapping akun (fail-closed tanpa CSV
                // parsial), tidak pernah menulis ledger.
                Action::make('ekspor_jurnal_csv')
                    ->label('Ekspor Jurnal CSV')
                    ->visible(static function (): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->can('notifications.accounting-exports.create');
                    })
                    ->form([
                        DatePicker::make('date_from')
                            ->label('Tanggal awal')
                            ->required()
                            ->helperText('Format Y-m-d.'),
                        DatePicker::make('date_to')
                            ->label('Tanggal akhir')
                            ->required()
                            ->helperText('Format Y-m-d; tidak boleh mendahului tanggal awal.'),
                        Select::make('project_id')
                            ->label('Proyek')
                            ->options(static fn (): array => self::journalProjectOptions())
                            ->nullable()
                            ->searchable()
                            ->helperText('Kosong untuk seluruh proyek dalam scope baca Anda.'),
                    ])
                    ->action(static function (array $data): mixed {
                        $actor = auth()->user();

                        if (! $actor instanceof User || ! $actor->can('notifications.accounting-exports.create')) {
                            abort(403);
                        }

                        $projectId = isset($data['project_id']) && $data['project_id'] !== null && $data['project_id'] !== ''
                            ? (int) $data['project_id']
                            : null;

                        try {
                            $csv = app(AccountingExportService::class)->journalCsv(
                                $projectId,
                                self::normalizeFormDate($data['date_from'] ?? null) ?? '',
                                self::normalizeFormDate($data['date_to'] ?? null) ?? '',
                                $actor,
                            );
                        } catch (AuthorizationException) {
                            abort(403);
                        } catch (ModelNotFoundException) {
                            Notification::make()
                                ->title('Proyek tidak ditemukan atau tidak lagi terbaca.')
                                ->danger()
                                ->send();

                            return null;
                        } catch (DomainException $e) {
                            if ($e->getMessage() !== 'ACCOUNTING_ACCOUNT_MAPPING_MISSING') {
                                throw $e;
                            }

                            Notification::make()
                                ->title('Mapping akun jurnal untuk satu kategori dalam rentang belum terisi pada konfigurasi accounting (ACCOUNTING_ACCOUNT_MAPPING_MISSING); ekspor dibatalkan tanpa berkas.')
                                ->danger()
                                ->send();

                            return null;
                        }

                        return response()->streamDownload(
                            static function () use ($csv): void {
                                echo $csv;
                            },
                            'jurnal-'.now()->format('Ymd').'.csv',
                            ['Content-Type' => 'text/csv'],
                        );
                    }),
            ])
            ->actions([
                ViewAction::make(),
            ])
            ->bulkActions([
                //
            ]);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canUpdate(Model $record): bool
    {
        // Ledger append-only: tidak ada jalur ubah kas.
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
            'index' => ListFinancialTransactions::route('/'),
            'create' => CreateFinancialTransaction::route('/create'),
            'view' => ViewFinancialTransaction::route('/{record}'),
        ];
    }

    /**
     * Opsi proyek untuk ekspor jurnal: proyek dalam scope
     * baca lenient aktor (pola projectOptions halaman
     * laporan: aktor platform tanpa filter; aktor terikat
     * hanya company-nya, dan bila terikat cabang hanya
     * baris branch-nya sendiri atau level company).
     * Proyek Closed tetap masuk opsi (jurnal historis);
     * AccountingExportService memeriksa ulang scope sebelum
     * membaca kas.
     *
     * @return array<int, string>
     */
    private static function journalProjectOptions(): array
    {
        $query = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->orderBy('id');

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

        $options = [];
        foreach ($query->get() as $project) {
            $options[(int) $project->id] = trim(((string) $project->code).' - '.((string) $project->name));
        }

        return $options;
    }

    /**
     * Opsi RabItem proyek terpilih (tanpa proyek: kosong).
     * Item terarsip dikecualikan; service memeriksa ulang
     * usability se-proyek sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function rabItemOptionsForProject(mixed $projectId): array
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

    /**
     * Opsi PO proyek terpilih (tanpa proyek: kosong). PO
     * terarsip dikecualikan; service memeriksa ulang
     * kepemilikan proyek sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function purchaseOrderOptionsForProject(mixed $projectId): array
    {
        if (! is_numeric($projectId) || (int) $projectId <= 0) {
            return [];
        }

        return PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', (int) $projectId)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(static fn (PurchaseOrder $po): array => [
                (int) $po->id => $po->number !== null && trim((string) $po->number) !== ''
                    ? trim((string) $po->number)
                    : 'PO #'.(int) $po->id,
            ])
            ->all();
    }
}
