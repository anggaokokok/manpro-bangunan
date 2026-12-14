<?php

namespace App\Domains\FieldHR\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu catatan kehadiran per orang per hari (Task 7 Tahap 6):
 * entitas TERPISAH PENUH dari ManpowerEntry (ruling C-6) —
 * tidak ada derivasi otomatis, tidak ada sinkronisasi dua
 * arah, dan tidak ada pembacaan manpower untuk mengisinya
 * (atau sebaliknya). Manpower tetap menghitung yang hadir di
 * laporan harian; attendance mencatat status per orang
 * termasuk Absent/Sick/Leave yang tidak terwakili manpower.
 *
 * Tepat satu sumber terisi per baris: `worker_id` XOR
 * `subcontractor_id` (ditegakkan AttendanceService, pola
 * ManpowerEntry). Baris worker selalu headcount 1; baris
 * subkon membawa headcount jumlah kru dan berlaku untuk
 * status apa pun termasuk Absent sebagai ukuran kru yang
 * dijadwalkan. `daily_report_id` nullable opsional murni
 * penelusuran (proyek + tanggal harus cocok; status laporan
 * tidak diperiksa). Status apa pun (termasuk Absent) adalah
 * record terposting yang sah — tidak ada lifecycle Draft.
 *
 * `company_id`/`branch_id` selalu diturunkan dari proyek
 * pemilik. Scope mengikuti semantik entitas baru: model
 * sengaja tidak memakai $branchScoped, filter lenient
 * diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan pembuatan/
 * perubahan memeriksa withinScope strict lewat service.
 */
class Attendance extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_PRESENT = 'Present';

    public const STATUS_ABSENT = 'Absent';

    public const STATUS_SICK = 'Sick';

    public const STATUS_LEAVE = 'Leave';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'daily_report_id',
        'worker_id',
        'subcontractor_id',
        'headcount',
        'trade',
        'work_date',
        'status',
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
            'headcount' => 'integer',
            'work_date' => 'date',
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
     * @return BelongsTo<DailyReport, $this>
     */
    public function dailyReport(): BelongsTo
    {
        return $this->belongsTo(DailyReport::class);
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /**
     * @return BelongsTo<Subcontractor, $this>
     */
    public function subcontractor(): BelongsTo
    {
        return $this->belongsTo(Subcontractor::class);
    }

    /**
     * Pencatat attendance (FK `recorded_by`): aktor create;
     * tidak berubah saat update.
     *
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
