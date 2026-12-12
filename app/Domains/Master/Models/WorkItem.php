<?php

namespace App\Domains\Master\Models;

use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkItem extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    /**
     * Master item pekerjaan ter-scope company/cabang: global scope
     * BranchScope menyaring daftar sesuai CompanyContext (pola Task 9).
     *
     * WorkItem adalah template master di luar proyek; ia bukan RabItem.
     * Tahap 2 menyalin nilai template ini (termasuk komponen AHSP-nya)
     * ke RabItem berversi, bukan menautkan transaksi ke WorkItem.
     */
    protected bool $branchScoped = true;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'code',
        'name',
        'unit_id',
        'category_id',
        'specification',
        'currency_code',
        'is_active',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency_code' => 'IDR',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Harga satuan AHSP template ini: jumlah coefficient x unit_price
     * seluruh baris AHSP miliknya, dihitung bcmath tanpa float.
     *
     * Semantik NORMALISASI FINAL (ruling Task 11/fix wave): tiap baris
     * dihitung eksak pada skala 6 (koefisien <=4dp x harga 2dp eksak
     * <=6dp, tanpa truncate per-baris), total diakumulasi pada skala 6,
     * lalu dinormalisasi SEKALI di akhir dengan pembulatan half-up ke
     * 2dp. Tanpa baris AHSP menghasilkan '0.00'.
     *
     * unit_price setiap baris didenominasi currency_code milik WorkItem
     * ini (default IDR); penjumlahan hanya menjumlah baris se-template,
     * sehingga tidak ada konversi mata uang di sini.
     */
    public function ahspUnitPrice(): string
    {
        $total = '0.000000';

        foreach ($this->ahspLines()->get() as $line) {
            $total = bcadd($total, bcmul((string) $line->coefficient, (string) $line->unit_price, 6), 6);
        }

        return $this->normalizeHalfUpToTwoDecimals($total);
    }

    /**
     * Bulatkan nilai skala-6 ke 2dp half-up (setengah menjauhi nol):
     * nilai non-negatif ditambah 0.005 lalu di-truncate ke 2dp; nilai
     * negatif dikurangi 0.005 lalu di-truncate ke 2dp (jalur negatif
     * tidak sah di domain harga, tetapi ditangani benar bila muncul).
     */
    private function normalizeHalfUpToTwoDecimals(string $totalScale6): string
    {
        $isNegative = bccomp($totalScale6, '0', 6) < 0;
        $adjusted = $isNegative
            ? bcsub($totalScale6, '0.005000', 6)
            : bcadd($totalScale6, '0.005000', 6);

        return bcadd($adjusted, '0', 2);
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
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<WorkItemCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(WorkItemCategory::class, 'category_id');
    }

    /**
     * @return HasMany<AhspLine, $this>
     */
    public function ahspLines(): HasMany
    {
        return $this->hasMany(AhspLine::class);
    }
}
