<?php

namespace App\Domains\Notifications\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Satu baris rekaman pengiriman notifikasi (fondasi Tahap 8).
 *
 * Baris hanya lahir lewat NotificationDispatcher: sukses tercatat
 * sent, kegagalan channel tercatat failed, penerima kosong tercatat
 * skipped. Log bersifat append-only dari sudut pandang aplikasi
 * (tidak ada jalur CRUD; resource panel read-only), tanpa
 * SoftDeletes — riwayat pengiriman tidak pernah diarsipkan diam-diam.
 */
class NotificationLog extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory;

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    /**
     * @var list<string>
     */
    public const CHANNELS = [
        self::CHANNEL_EMAIL,
        self::CHANNEL_WHATSAPP,
    ];

    public const TYPE_APPROVAL_SLA_BREACHED = 'approval_sla_breached';

    public const TYPE_GUARANTEE_EXPIRING_SOON = 'guarantee_expiring_soon';

    public const TYPE_GUARANTEE_EXPIRED = 'guarantee_expired';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_APPROVAL_SLA_BREACHED,
        self::TYPE_GUARANTEE_EXPIRING_SOON,
        self::TYPE_GUARANTEE_EXPIRED,
    ];

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_SENT,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'channel',
        'type',
        'subject_type',
        'subject_id',
        'recipient',
        'payload',
        'status',
        'error_message',
        'actor_id',
        'sent_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'subject_id' => 'integer',
            'payload' => 'array',
            'actor_id' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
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
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
