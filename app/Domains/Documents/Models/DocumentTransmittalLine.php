<?php

namespace App\Domains\Documents\Models;

use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu baris transmittal: referensi ke satu DocumentAttachment
 * existing yang dikirim. Baris bukan salinan berkas — metadata
 * dokumen dibaca lewat relasi `attachment()`.
 *
 * Pasangan (transmittal, attachment) unik: attachment yang sama
 * tidak dapat dikirim dua kali dalam satu transmittal. Baris hanya
 * dapat diubah selama header Draft, dan penghapusannya dari draft
 * memakai forceDelete di DocumentTransmittalService (ruling C-14,
 * preseden ScheduleService::removeDependency) agar attachment yang
 * sama dapat ditambahkan ulang tanpa tabrakan unique DB — trait
 * SoftDeletes di sini mengikuti pola header, bukan mekanisme
 * removeLine.
 *
 * Scope mengikuti header: tidak memakai $branchScoped; baca
 * lenient dan mutasi strict terhadap header induknya lewat
 * DocumentTransmittalLinePolicy/service.
 */
class DocumentTransmittalLine extends Model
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
        'document_transmittal_id',
        'document_attachment_id',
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
     * @return BelongsTo<DocumentTransmittal, $this>
     */
    public function transmittal(): BelongsTo
    {
        return $this->belongsTo(DocumentTransmittal::class, 'document_transmittal_id');
    }

    /**
     * @return BelongsTo<DocumentAttachment, $this>
     */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(DocumentAttachment::class, 'document_attachment_id');
    }
}
