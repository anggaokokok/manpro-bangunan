<?php

namespace App\Domains\Contract\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tender minimal sampai pemenang melahirkan Project dan Contract.
 *
 * Scope mengikuti semantik entitas baru Tahap 2 (pola Project): model
 * ini sengaja tidak memakai $branchScoped, sehingga BranchScope strict
 * tidak menyembunyikan baris branch-null; filter lenient diterapkan
 * pada query resource/policy (withinReadScope), mutasi memeriksa
 * withinScope strict lewat TenderService.
 *
 * `awarded_bid_id` menunjuk bid pemenang sesudah award (kolom lahir
 * pada migrasi penambah 000037 sesudah tender_bids ada); arah kanonis
 * bid pemenang tetap tender_bids.is_winner.
 */
class Tender extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_OPEN = 'Open';

    public const STATUS_AWARDED = 'Awarded';

    public const STATUS_CANCELLED = 'Cancelled';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'code',
        'title',
        'client_id',
        'estimated_value',
        'currency_code',
        'submission_deadline',
        'status',
        'awarded_bid_id',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_OPEN,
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
            'estimated_value' => 'decimal:2',
            'submission_deadline' => 'date',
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
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return HasMany<TenderParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(TenderParticipant::class);
    }

    /**
     * Semua bid pada tender ini, lewat peserta: bid menyimpan
     * tender_id denormalisasi untuk pemeriksaan award, tetapi relasi
     * kanonis model tetap hasManyThrough peserta.
     *
     * @return HasManyThrough<TenderBid, TenderParticipant, $this>
     */
    public function bids(): HasManyThrough
    {
        return $this->hasManyThrough(
            TenderBid::class,
            TenderParticipant::class,
            'tender_id',
            'participant_id',
            'id',
            'id',
        );
    }

    /**
     * @return HasMany<TenderClarification, $this>
     */
    public function clarifications(): HasMany
    {
        return $this->hasMany(TenderClarification::class);
    }

    /**
     * @return BelongsTo<TenderBid, $this>
     */
    public function awardedBid(): BelongsTo
    {
        return $this->belongsTo(TenderBid::class, 'awarded_bid_id');
    }

    /**
     * Kontrak hasil award (sisi terbalik contracts.tender_id).
     *
     * @return HasOne<Contract, $this>
     */
    public function contract(): HasOne
    {
        return $this->hasOne(Contract::class);
    }
}
