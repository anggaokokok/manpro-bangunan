<?php

namespace App\Domains\Contract\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Peserta tender (teks bebas — peserta belum tentu master supplier).
 *
 * company/branch adalah turunan tender induknya dan selalu ditulis
 * TenderService dari tender, bukan dari input bebas. Scope mengikuti
 * pola entitas baru Tahap 2: tidak memakai $branchScoped; keputusan
 * per-record lewat tender induk (withinReadScope baca, withinScope
 * putus).
 */
class TenderParticipant extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'tender_id',
        'participant_name',
        'contact_name',
        'contact_phone',
        'contact_email',
        'notes',
    ];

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
     * @return BelongsTo<Tender, $this>
     */
    public function tender(): BelongsTo
    {
        return $this->belongsTo(Tender::class);
    }

    /**
     * @return HasMany<TenderBid, $this>
     */
    public function bids(): HasMany
    {
        return $this->hasMany(TenderBid::class, 'participant_id');
    }
}
