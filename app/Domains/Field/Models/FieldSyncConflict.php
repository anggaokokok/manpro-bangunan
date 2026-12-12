<?php

namespace App\Domains\Field\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Antrean konflik sinkronisasi offline: satu item antrean
 * lapangan yang tidak dapat menjadi record server yang sah
 * dicatat di sini (payload ringkas tanpa isi berkas) untuk
 * koreksi manual manusia. Baris ini tidak pernah menjadi data
 * lapangan — laporan/entry tetap lahir hanya lewat service
 * kanonis Task 1–3, selalu Draft.
 *
 * Identitas konflik adalah komposit `(company_id, client_uuid)`
 * per ruling K4: UUID yang sama antar-company adalah item
 * berbeda dan baris konflik company lain tidak pernah
 * dikembalikan ke pengirim asing. `reason_code` adalah kode
 * exception penyebab atau nama field ValidationException
 * pertama; `payload` hanya ringkasan (nama file, tipe, ukuran).
 *
 * Lifecycle: Open -> Resolved hanya lewat FieldSyncService::
 * resolveConflict (penandaan resolved_by/resolved_at + satu
 * audit manual `resolved`); resolve tidak membuat/mengubah
 * data lapangan apa pun.
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan
 * per-record pada policy (withinReadScope), sedangkan resolve
 * memeriksa withinScope strict lewat service/policy.
 */
class FieldSyncConflict extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_OPEN = 'Open';

    public const STATUS_RESOLVED = 'Resolved';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'actor_id',
        'client_uuid',
        'reason_code',
        'payload',
        'status',
        'resolved_by',
        'resolved_at',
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
            'payload' => 'array',
            'resolved_at' => 'datetime',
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
     * Pengirim item yang konflik (FK `actor_id`).
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Penyelesai konflik (FK `resolved_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
