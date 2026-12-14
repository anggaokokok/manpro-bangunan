<?php

namespace App\Domains\Finance\Models;

use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris termin per RabItem (fondasi Tahap 7, Task 2):
 * snapshot kumulatif saat termin dibuat — `cumulative_volume`
 * adalah hasil hitung ulang Σ `period_volume` entry Approved
 * ber-`period_end` ≤ opname pemicu (bukan snapshot
 * `cumulative_volume` entry terakhir), `cumulative_amount` =
 * bcmul(volume, harga snapshot item, 2), `prior_gross_amount`
 * adalah Σ gross termin mengikat sebelumnya ber-`period_end` <
 * pemicu, `gross_amount` adalah selisihnya, dan retensi/net
 * diturunkan dari persen snapshot header. Baris tidak pernah
 * ditulis ulang sesudah lahir dan sengaja tanpa SoftDeletes;
 * audit generik baris ditekan service (pembuatan termin adalah
 * satu audit header).
 *
 * Scope mengikuti entitas induknya: model tidak memakai
 * $branchScoped; `company_id`/`branch_id` selalu turunan header.
 */
class InvoiceLine extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'invoice_id',
        'rab_item_id',
        'cumulative_volume',
        'unit_price',
        'cumulative_amount',
        'prior_gross_amount',
        'gross_amount',
        'retention_amount',
        'net_amount',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cumulative_volume' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'cumulative_amount' => 'decimal:2',
            'prior_gross_amount' => 'decimal:2',
            'gross_amount' => 'decimal:2',
            'retention_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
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
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<RabItem, $this>
     */
    public function rabItem(): BelongsTo
    {
        return $this->belongsTo(RabItem::class);
    }
}
