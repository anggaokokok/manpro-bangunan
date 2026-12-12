<?php

namespace App\Domains\Procurement\Models;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Support\HasAuditLog;
use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Penerimaan barang: bukti material masuk gudang proyek dari satu
 * PO material Issued (satu-satunya sumber penerimaan material).
 * Lifecycle: Draft -> Confirmed. Draft tidak menggerakkan stok,
 * `received_quantity` baris PO, maupun nomor; stok benar-benar
 * masuk hanya saat `confirm()` menulis movement IN lewat
 * StockService::recordReceiptIn dalam transaksinya.
 *
 * `company_id`/`branch_id`/`project_id` adalah denormalisasi dari
 * PO pemilik (bukan input bebas). `number` null selama Draft dan
 * terisi dari DocumentNumberService tipe `goods_receipt` hanya
 * saat Confirmed. Surat jalan adalah DocumentAttachment bertipe
 * existing `delivery_note` yang menempel pada penerimaan ini lewat
 * jalur kanonis tunggal DocumentAttachmentService (bukan upload
 * jalur kedua); `delivery_note_no` hanyalah nomor surat jalan
 * eksternal supplier sebagai teks bebas.
 *
 * Penerimaan parsial didukung: sesudah confirm sebagian PO tetap
 * Issued dan penerimaan berikutnya tetap sah; bila seluruh baris
 * PO sudah diterima penuh, confirm menulis status PO Completed.
 *
 * Scope mengikuti semantik entitas baru: model sengaja tidak
 * memakai $branchScoped, sehingga BranchScope strict tidak
 * menyembunyikan baris branch-null dari binding/list; filter
 * lenient diterapkan pada query resource dan keputusan per-record
 * pada policy (withinReadScope), sedangkan mutasi memeriksa
 * withinScope strict lewat GoodsReceiptService/policy.
 * Transisi status hanya lewat service.
 */
class GoodsReceipt extends Model
{
    use HasAuditLog, HasCompanyBranch, HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_CONFIRMED = 'Confirmed';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'purchase_order_id',
        'number',
        'status',
        'received_date',
        'delivery_note_no',
        'confirmed_by',
        'confirmed_at',
        'notes',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_date' => 'date',
            'confirmed_at' => 'datetime',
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
     * PO material asal penerimaan (satu-satunya sumber material masuk).
     *
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Pengonfirmasi penerimaan (FK `confirmed_by`, diisi saat confirm).
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * Baris penerimaan, terurut id pembuatan.
     *
     * @return HasMany<GoodsReceiptLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class)->orderBy('id');
    }

    /**
     * Surat jalan berversi yang menempel pada penerimaan ini,
     * terbaru dulu; histori penuh (termasuk Superseded) tetap dapat
     * diquery dari relasi ini (pola MaterialApproval::certificates).
     *
     * @return MorphMany<DocumentAttachment, $this>
     */
    public function deliveryNotes(): MorphMany
    {
        return $this->morphMany(DocumentAttachment::class, 'attachable')
            ->where('type', 'delivery_note')
            ->orderByDesc('revision_number');
    }
}
