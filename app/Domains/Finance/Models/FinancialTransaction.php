<?php

namespace App\Domains\Finance\Models;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ledger kas proyek (fondasi Tahap 7, Task 1): satu baris per
 * peristiwa kas — penerimaan termin, pembayaran hutang/upah,
 * pelepasan retensi (task pemiliknya sesudah ini), dan kas
 * manual direct/overhead/other. Semua jalur tersebut MENULIS
 * lewat tabel ini; tidak ada penulis kas lain.
 *
 * `amount` adalah nilai absolut > 0 dalam `currency_code`
 * transaksi dan arahnya dipisah `direction` (`in` untuk
 * termin_receipt/other_income, `out` untuk sisanya).
 * `exchange_rate_to_project` adalah snapshot kurs beku
 * (currency transaksi -> currency proyek pada
 * `transaction_date`) dan `amount_project_currency` adalah
 * `bcmul(amount, rate, 2)` yang tersimpan — keduanya tidak
 * pernah dihitung ulang sesudah baris lahir.
 * `allocation_amount`/`allocation_currency_code` adalah
 * konversi nominal yang sama ke mata uang target alokasi
 * (invoice/payable/payroll), diisi hanya jalur alokasi
 * pemiliknya; kas manual selalu null di kedua kolom itu.
 *
 * Kategori `overhead` hanya level proyek: baris overhead
 * tidak pernah ber-`rab_item_id` (ditegakkan service manual;
 * Task 8 menghitungnya sebagai actual proyek). Kolom
 * `invoice_id` adalah penunjuk termin; FK-nya ditutup di
 * Task 2 sesudah tabel invoices lahir (ruling P4).
 *
 * Sengaja tanpa SoftDeletes dan tanpa kolom status: ledger
 * append-only, koreksi lewat baris baru berlawanan arah pada
 * domain pemiliknya, bukan ubah/hapus baris. Scope mengikuti
 * semantik entitas baru: model tidak memakai $branchScoped;
 * baca lenient lewat policy/resource, tulis strict lewat
 * FinancialTransactionService. `company_id`/`branch_id`
 * selalu diturunkan dari proyek.
 */
class FinancialTransaction extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory;

    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    public const CATEGORY_TERMIN_RECEIPT = 'termin_receipt';

    public const CATEGORY_PAYABLE_PAYMENT = 'payable_payment';

    public const CATEGORY_PAYROLL_PAYMENT = 'payroll_payment';

    public const CATEGORY_RETENTION_RELEASE = 'retention_release';

    public const CATEGORY_DIRECT_COST = 'direct_cost';

    public const CATEGORY_OVERHEAD = 'overhead';

    public const CATEGORY_OTHER_INCOME = 'other_income';

    public const CATEGORY_OTHER_EXPENSE = 'other_expense';

    /**
     * Kategori yang boleh lahir lewat jalur kas manual
     * (`createManual`); kategori sistem di atasnya hanya
     * ditulis method alokasi task pemiliknya.
     *
     * @var list<string>
     */
    public const MANUAL_CATEGORIES = [
        self::CATEGORY_DIRECT_COST,
        self::CATEGORY_OVERHEAD,
        self::CATEGORY_OTHER_INCOME,
        self::CATEGORY_OTHER_EXPENSE,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'direction',
        'category',
        'transaction_date',
        'amount',
        'currency_code',
        'exchange_rate_to_project',
        'amount_project_currency',
        'allocation_amount',
        'allocation_currency_code',
        'rab_item_id',
        'purchase_order_id',
        'payable_id',
        'invoice_id',
        'payroll_entry_id',
        'contract_id',
        'retention_stage',
        'counterparty_name',
        'reference',
        'notes',
        'recorded_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'decimal:2',
            'exchange_rate_to_project' => 'decimal:6',
            'amount_project_currency' => 'decimal:2',
            'allocation_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<Payable, $this>
     */
    public function payable(): BelongsTo
    {
        return $this->belongsTo(Payable::class);
    }

    /**
     * Termin (invoice) yang dilunasi kas ini. Model Invoice
     * lahir di Task 2; relasi ini aktif sesudahnya.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<PayrollEntry, $this>
     */
    public function payrollEntry(): BelongsTo
    {
        return $this->belongsTo(PayrollEntry::class);
    }

    /**
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * Pencatat kas (FK `recorded_by`): aktor penulis baris.
     *
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
