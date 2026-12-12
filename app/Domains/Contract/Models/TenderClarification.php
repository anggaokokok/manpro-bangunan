<?php

namespace App\Domains\Contract\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Klarifikasi tender (pertanyaan, jawaban, tanggal klarifikasi).
 *
 * Status Answered hanya ditetapkan TenderService ketika jawaban
 * terisi lewat service (addClarification/answerClarification), bukan
 * dihitung dari form bebas. company/branch turunan tender induk.
 */
class TenderClarification extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_OPEN = 'Open';

    public const STATUS_ANSWERED = 'Answered';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'tender_id',
        'question',
        'answer',
        'clarified_at',
        'status',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_OPEN,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'clarified_at' => 'date',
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
     * @return BelongsTo<Tender, $this>
     */
    public function tender(): BelongsTo
    {
        return $this->belongsTo(Tender::class);
    }
}
