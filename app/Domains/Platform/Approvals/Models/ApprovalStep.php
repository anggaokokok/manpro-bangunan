<?php

namespace App\Domains\Platform\Approvals\Models;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Snapshot satu langkah rantai pada saat submit: role_name adalah
 * string peran saat itu (tidak ada FK ke tabel roles), sehingga
 * perubahan konfigurasi sesudahnya tidak menulis ulang pengajuan
 * yang sedang berjalan. Bila aktor bertindak lewat delegasi,
 * acted_by adalah aktor nyata dan on_behalf_of adalah delegator.
 */
class ApprovalStep extends Model
{
    use HasAuditLog;

    public const STATUS_PENDING = 'Pending';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'approval_request_id',
        'step_order',
        'role_name',
        'label',
        'status',
        'acted_by',
        'acted_at',
        'note',
        'on_behalf_of',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'acted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ApprovalRequest, $this>
     */
    public function approvalRequest(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of');
    }
}
