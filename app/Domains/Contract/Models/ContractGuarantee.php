<?php

namespace App\Domains\Contract\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Jaminan kontrak (performance/advance payment/maintenance/bid/lainnya).
 *
 * Kedaluwarsa pada tahap ini adalah DATA + status terhitung saja
 * (`guaranteeStatus`): Expired bila tanggal yang ditanya melewati
 * `expires_on`, ExpiringSoon bila selisihnya 0–30 hari, selain itu
 * Active. Ambang 30 hari adalah keputusan builder eksplisit plan ini.
 * Notifikasi peringatan adalah Tahap 8, bukan bagian model ini.
 *
 * Scope mengikuti pola entitas baru Tahap 2: tidak memakai
 * $branchScoped; baca lenient lewat policy yang mengikuti kontrak
 * induknya, mutasi strict (lihat ContractGuaranteePolicy).
 */
class ContractGuarantee extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const TYPE_PERFORMANCE = 'Performance';

    public const TYPE_ADVANCE_PAYMENT = 'AdvancePayment';

    public const TYPE_MAINTENANCE = 'Maintenance';

    public const TYPE_BID = 'Bid';

    public const TYPE_OTHER = 'Other';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_PERFORMANCE,
        self::TYPE_ADVANCE_PAYMENT,
        self::TYPE_MAINTENANCE,
        self::TYPE_BID,
        self::TYPE_OTHER,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'contract_id',
        'type',
        'amount',
        'currency_code',
        'issuer',
        'issued_date',
        'expires_on',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => self::TYPE_PERFORMANCE,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'issued_date' => 'date',
            'expires_on' => 'date',
        ];
    }

    /**
     * Status kadaluarsa terhitung pada tanggal $on (bagian tanggalnya):
     * 'Expired' bila $on > expires_on; 'ExpiringSoon' bila selisih
     * expires_on − $on antara 0 dan 30 hari; selain itu 'Active'.
     */
    public function guaranteeStatus(DateTimeImmutable $on): string
    {
        $onDate = new DateTimeImmutable($on->format('Y-m-d'));
        $expiresOn = $this->expires_on instanceof DateTimeInterface
            ? new DateTimeImmutable($this->expires_on->format('Y-m-d'))
            : new DateTimeImmutable((string) $this->expires_on);

        if ($onDate > $expiresOn) {
            return 'Expired';
        }

        if ((int) $onDate->diff($expiresOn)->days <= 30) {
            return 'ExpiringSoon';
        }

        return 'Active';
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
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }
}
