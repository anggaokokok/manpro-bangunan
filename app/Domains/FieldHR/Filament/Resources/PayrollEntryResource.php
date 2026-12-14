<?php

namespace App\Domains\FieldHR\Filament\Resources;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\FieldHR\Filament\Resources\Pages\CreatePayrollEntry;
use App\Domains\FieldHR\Filament\Resources\Pages\ListPayrollEntries;
use App\Domains\FieldHR\Filament\Resources\Pages\ViewPayrollEntry;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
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
use UnitEnum;

/**
 * Resource payroll: form create (proyek mengecualikan Closed,
 * periode awal/akhir, tepat satu sumber worker/subkon aktif
 * terfilter closure query, RabItem proyek opsional, amount
 * teks desimal manual) memanggil PayrollEntryService. TIDAK
 * ADA halaman edit: payroll adalah rekap kewajiban terposting
 * — koreksi lewat entri baru. Kolom `status` (Open/
 * PartiallyPaid/Paid, Task 6) tampil pada tabel/infolist dan
 * aksi `pay` pada tabel daftar dan halaman view untuk status
 * Open|PartiallyPaid oleh pemegang permission
 * `finance.financial-transactions.create` — memanggil
 * FinancialTransactionService::payPayroll yang memeriksa
 * ulang scope strict/status/periode/plafon. Halaman
 * create/edit tidak berubah: status tidak dapat diisi form
 * (default model/DB `Open`).
 *
 * Daftar mengikuti semantik baca lenient entitas baru:
 * aktor platform tanpa filter; aktor terikat hanya
 * company-nya, dan bila terikat cabang hanya baris
 * branch-nya sendiri atau baris level company (branch
 * null). Record proyek Closed tetap terbaca sebagai
 * histori; service tetap memeriksa ulang scope strict +
 * Closed + kedua periode sebelum tulis dan alokasi nomor.
 */
class PayrollEntryResource extends Resource
{
    protected static ?string $model = PayrollEntry::class;

    protected static string|UnitEnum|null $navigationGroup = 'Mutu, K3 & SDM';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static ?int $navigationSort = 9;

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
     * Petakan kode exception domain PayrollEntryService
     * menjadi error field form agar kegagalan bisnis tampil
     * sebagai validation error, bukan HTTP 500 (pola
     * ToolboxMeetingResource).
     */
    public static function mapDomainExceptionToValidation(DomainException $e): ValidationException
    {
        $field = match ($e->getMessage()) {
            'PERIOD_CLOSED', 'PERIOD_NOT_DEFINED' => 'period_start',
            'PAYROLL_WORKER_NOT_USABLE' => 'worker_id',
            'PAYROLL_SUBCONTRACTOR_NOT_USABLE' => 'subcontractor_id',
            'PAYROLL_RAB_ITEM_NOT_USABLE' => 'rab_item_id',
            default => 'project_id',
        };

        $messages = [
            'PROJECT_CLOSED' => 'Payroll tidak dapat dibuat untuk proyek Closed.',
            'PERIOD_CLOSED' => 'Periode upah sudah Closed; transaksi ditolak.',
            'PERIOD_NOT_DEFINED' => 'Periode upah belum terdefinisi; transaksi ditolak.',
            'PAYROLL_WORKER_NOT_USABLE' => 'Worker tidak aktif atau berada di luar scope proyek.',
            'PAYROLL_SUBCONTRACTOR_NOT_USABLE' => 'Subkontraktor tidak aktif atau berada di luar scope proyek.',
            'PAYROLL_RAB_ITEM_NOT_USABLE' => 'RabItem tidak milik proyek terpilih.',
        ];

        return ValidationException::withMessages([
            $field => [$messages[$e->getMessage()] ?? 'Data payroll tidak valid.'],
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
        return $schema
            ->components([
                Select::make('project_id')
                    ->label('Proyek')
                    ->relationship('project', 'name', static function (Builder $query): Builder {
                        // Opsi hanya proyek tidak Closed dalam scope
                        // lenient aktor (platform tanpa filter).
                        // Service tetap memeriksa ulang scope strict
                        // + Closed + kedua periode sebelum tulis.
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
                    ->helperText('Hanya proyek yang belum Closed di scope Anda. Company/cabang/mata uang payroll mengikuti proyek.'),
                DatePicker::make('period_start')
                    ->label('Awal periode upah')
                    ->required()
                    ->helperText('Format Y-m-d; periode tanggal ini diperiksa.'),
                DatePicker::make('period_end')
                    ->label('Akhir periode upah')
                    ->required()
                    ->helperText('Format Y-m-d; tidak boleh mendahului awal periode; periodenya juga diperiksa.'),
                Select::make('worker_id')
                    ->label('Worker')
                    ->options(static fn (Get $get): array => self::workerOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Isi worker ATAU subkontraktor — tepat satu. Hanya worker aktif se-scope proyek.'),
                Select::make('subcontractor_id')
                    ->label('Subkontraktor')
                    ->options(static fn (Get $get): array => self::subcontractorOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Isi subkontraktor ATAU worker — tepat satu. Hanya subkon aktif se-scope proyek.'),
                Select::make('rab_item_id')
                    ->label('RabItem (opsional)')
                    ->options(static fn (Get $get): array => self::rabItemOptionsForProject($get('project_id')))
                    ->nullable()
                    ->searchable()
                    ->preload()
                    ->helperText('Hanya RabItem proyek terpilih. Murni tautan penelusuran — kosong tetap sah.'),
                TextInput::make('amount')
                    ->label('Amount upah (manual)')
                    ->required()
                    ->helperText('Teks desimal dalam mata uang proyek, maksimal 2 digit desimal, lebih dari nol. Nilai manual apa adanya — bukan hitungan tarif/hari.'),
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
                TextEntry::make('number')
                    ->label('Nomor payroll')
                    ->placeholder('-'),
                TextEntry::make('worker.name')
                    ->label('Worker')
                    ->placeholder('-'),
                TextEntry::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->placeholder('-'),
                TextEntry::make('rabItem.code')
                    ->label('RabItem')
                    ->placeholder('-'),
                TextEntry::make('period_start')
                    ->label('Awal periode')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('period_end')
                    ->label('Akhir periode')
                    ->date()
                    ->placeholder('-'),
                TextEntry::make('amount')
                    ->label('Amount upah')
                    ->placeholder('-'),
                TextEntry::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        PayrollEntry::STATUS_OPEN, PayrollEntry::STATUS_PARTIALLY_PAID => 'warning',
                        PayrollEntry::STATUS_PAID => 'success',
                        default => 'gray',
                    }),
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
                TextColumn::make('number')
                    ->label('Nomor payroll')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('worker.name')
                    ->label('Worker')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('subcontractor.name')
                    ->label('Subkontraktor')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('period_start')
                    ->label('Awal periode')
                    ->date()
                    ->sortable(),
                TextColumn::make('period_end')
                    ->label('Akhir periode')
                    ->date()
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('Amount')
                    ->sortable(),
                TextColumn::make('currency_code')
                    ->label('Mata uang')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        PayrollEntry::STATUS_OPEN, PayrollEntry::STATUS_PARTIALLY_PAID => 'warning',
                        PayrollEntry::STATUS_PAID => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('recorder.name')
                    ->label('Dicatat oleh')
                    ->searchable()
                    ->placeholder('-'),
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
                Action::make('pay')
                    ->label('Bayar upah')
                    ->color('success')
                    ->form(static::payFormComponents())
                    ->visible(static fn (PayrollEntry $record): bool => PayrollEntryResource::canPay($record))
                    ->action(static function (PayrollEntry $record, array $data): void {
                        PayrollEntryResource::runPay($record, $data);
                    }),
            ])
            ->bulkActions([
                //
            ]);
    }

    /**
     * Komponen form aksi bayar (dipakai aksi tabel `pay` dan
     * aksi header halaman view): tanggal, nominal, mata uang
     * opsional (kosong = mata uang payroll), referensi, catatan.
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
                ->helperText('Kosong mengikuti mata uang upah.'),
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
     * Gerbang tampil aksi bayar: payroll Open|PartiallyPaid
     * dan aktor memegang permission buat transaksi kas;
     * service memeriksa ulang scope strict/status/periode/
     * plafon sebelum tulis (pola aksi bayar hutang Task 5).
     */
    public static function canPay(PayrollEntry $record): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && in_array($record->status, [PayrollEntry::STATUS_OPEN, PayrollEntry::STATUS_PARTIALLY_PAID], true)
            && $user->can('finance.financial-transactions.create');
    }

    /**
     * Jalankan aksi bayar tabel/view dan laporkan hasilnya
     * sebagai notifikasi (pola PayableResource::runPay).
     *
     * @param  array<string, mixed>  $data
     */
    public static function runPay(PayrollEntry $record, array $data): void
    {
        $actor = auth()->user();

        // Gerbang aksi bayar: permission buat transaksi kas;
        // service memeriksa ulang scope/Closed/status/periode/
        // plafon sebelum tulis kas dan transisi status.
        if (! $actor instanceof User || ! static::canPay($record)) {
            abort(403);
        }

        try {
            app(FinancialTransactionService::class)->payPayroll([
                'payroll_entry_id' => (int) $record->getKey(),
                'transaction_date' => static::normalizeFormDate($data['transaction_date'] ?? null),
                'amount' => $data['amount'] ?? null,
                'currency_code' => $data['currency_code'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);

            Notification::make()
                ->title('Pembayaran upah berhasil dicatat.')
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException) {
            Notification::make()
                ->title('Data pembayaran upah tidak valid.')
                ->danger()
                ->send();
        } catch (DomainException $e) {
            Notification::make()
                ->title(static::domainExceptionTitle($e))
                ->danger()
                ->send();
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title('Upah tidak ditemukan.')
                ->danger()
                ->send();
        }
    }

    /**
     * Judul notifikasi aksi bayar untuk kode exception domain
     * service kas (pola PayableResource::domainExceptionTitle).
     */
    public static function domainExceptionTitle(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'PROJECT_CLOSED' => 'Proyek sudah Closed; upah tidak dapat dibayar.',
            'PAYROLL_ALREADY_PAID' => 'Upah sudah lunas.',
            'FINANCE_ALLOCATION_EXCEEDS_REMAINING' => 'Nominal pembayaran melampaui sisa upah.',
            'EXCHANGE_RATE_NOT_FOUND' => 'Kurs mata uang pembayaran terhadap mata uang proyek tidak ditemukan.',
            'PERIOD_CLOSED' => 'Periode tanggal pembayaran sudah Closed.',
            'PERIOD_NOT_DEFINED' => 'Periode tanggal pembayaran belum terdefinisi.',
            default => 'Data pembayaran upah tidak valid.',
        };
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
            'index' => ListPayrollEntries::route('/'),
            'create' => CreatePayrollEntry::route('/create'),
            'view' => ViewPayrollEntry::route('/{record}'),
        ];
    }

    /**
     * Opsi worker aktif se-scope proyek terpilih (tanpa
     * proyek terpilih: company/branch aktor; platform tanpa
     * filter). Service tetap memeriksa ulang usability
     * master se-scope proyek sebelum tulis.
     *
     * @return array<int, string>
     */
    private static function workerOptionsForProject(mixed $projectId): array
    {
        $query = Worker::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id');

        self::applyMasterScope($query, $projectId);

        return $query->get()
            ->mapWithKeys(static fn (Worker $worker): array => [
                (int) $worker->id => trim((string) $worker->name) !== '' ? trim((string) $worker->name) : (string) $worker->code,
            ])
            ->all();
    }

    /**
     * Opsi subkon aktif se-scope proyek terpilih.
     *
     * @return array<int, string>
     */
    private static function subcontractorOptionsForProject(mixed $projectId): array
    {
        $query = Subcontractor::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id');

        self::applyMasterScope($query, $projectId);

        return $query->get()
            ->mapWithKeys(static fn (Subcontractor $subcontractor): array => [
                (int) $subcontractor->id => trim((string) $subcontractor->name) !== '' ? trim((string) $subcontractor->name) : (string) $subcontractor->code,
            ])
            ->all();
    }

    /**
     * Filter company/branch master mengikuti proyek terpilih
     * (branch master null atau sama dengan branch proyek —
     * pemeriksaan usability service). Tanpa proyek: company/
     * branch aktor; aktor platform tanpa filter.
     *
     * @param  Builder<Worker>|Builder<Subcontractor>  $query
     */
    private static function applyMasterScope(Builder $query, mixed $projectId): void
    {
        $project = is_numeric($projectId) && (int) $projectId > 0
            ? Project::query()->withoutGlobalScopes()->whereNull('deleted_at')->find((int) $projectId)
            : null;
        $actor = auth()->user();

        $companyId = $project !== null
            ? (int) $project->company_id
            : ($actor instanceof User && $actor->company_id !== null ? (int) $actor->company_id : null);
        $branchId = $project !== null
            ? ($project->branch_id !== null ? (int) $project->branch_id : null)
            : ($actor instanceof User && $actor->branch_id !== null ? (int) $actor->branch_id : null);
        $hasBranchScope = $project !== null || ($actor instanceof User && $actor->company_id !== null);

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        if ($hasBranchScope) {
            if ($branchId !== null) {
                $query->where(static function (Builder $query) use ($branchId): void {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branchId);
                });
            } else {
                $query->whereNull('branch_id');
            }
        }
    }

    /**
     * Opsi RabItem proyek terpilih (tanpa proyek: kosong).
     * Tautan murni penelusuran; service memeriksa ulang
     * proyek yang sama sebelum tulis.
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
}
