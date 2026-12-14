<?php

namespace App\Domains\Contract\Models;

use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Catatan serah terima proyek (Task 7 Tahap 8, spec §9.7): tepat satu
 * catatan bertipe PHO (serah terima sementara) dan/atau satu bertipe
 * FHO (serah terima akhir) per proyek — unique `(project_id, type)`
 * di migrasi adalah penguncinya. Tidak ada kolom status: pencatatan
 * serah terima bukan mesin status, dan status proyek tetap hanya
 * Draft|Active|Closed (Completed adalah status Contract).
 *
 * Berita acara serah terima adalah DocumentAttachment bertipe
 * `signed_minutes` yang menempel pada catatan ini (relasi
 * `attachments()` terfilter tipe itu); attachment BA lahir bersama
 * catatan lewat ProjectHandoverService dalam satu transaksi.
 * `company_id`/`branch_id` selalu diturunkan dari proyek pemiliknya.
 *
 * Scope mengikuti semantik entitas baru Tahap 2 (pola Project): model
 * ini sengaja tidak memakai $branchScoped, filter lenient diterapkan
 * pada keputusan per-record (policy), sedangkan mutasi memeriksa
 * withinScope strict terhadap proyek lewat ProjectHandoverService.
 */
class ProjectHandover extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const TYPE_PHO = 'PHO';

    public const TYPE_FHO = 'FHO';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'type',
        'handover_date',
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
            'handover_date' => 'date',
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
     * Aktor yang mencatat serah terima (FK `recorded_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Berita acara serah terima: lampiran `signed_minutes` yang
     * menempel pada catatan ini.
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->where('type', 'signed_minutes');
    }
}
