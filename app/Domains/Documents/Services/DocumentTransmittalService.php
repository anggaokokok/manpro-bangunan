<?php

namespace App\Domains\Documents\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Models\DocumentTransmittalLine;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah transmittal dan transisi
 * lifecycle-nya: Draft -> Sent -> Received.
 *
 * Transmittal adalah surat pengantar resmi atas kumpulan
 * attachment EXISTING (baris adalah referensi FK; berkas tidak
 * disalin/diunggah ulang di sini). Service ini tidak memiliki
 * approval chain (verifikasi §5.3: transmittal bukan gate
 * terkunci) dan tidak memanggil ApprovalService.
 *
 * Urutan create mengikuti protokol P-12 (pola
 * ContractService::create): seluruh validasi — proyek ditemukan
 * & tidak terarsip, aktor se-scope strict, proyek tidak Closed,
 * pengirim/penerima non-kosong, dan pemeriksaan setiap baris awal
 * — selesai SEBELUM nomor dialokasikan lewat
 * DocumentNumberService, dan alokasi itu berjalan sebelum
 * DB::transaction pembuatan header+baris dibuka. Kegagalan
 * validasi tidak membakar nomor; nomor yang sudah teralokasi
 * boleh hangus bila pembuatan sesudahnya gagal.
 *
 * Pemeriksaan baris (create & addLine): attachment ditemukan
 * lewat findOrFail pola existing (ModelNotFoundException,
 * ruling C-15 — tidak ada kode domain baru untuk kasus itu);
 * company attachment wajib sama dengan company transmittal
 * (`TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE`), attachment berproyek
 * wajib seproyek dengan transmittal
 * (`TRANSMITTAL_ATTACHMENT_CROSS_PROJECT`), dan pasangan
 * (transmittal, attachment) belum ada barisnya
 * (`TRANSMITTAL_ATTACHMENT_DUPLICATE`). Gerbang status
 * attachment HANYA ditegakkan di send() (keputusan produk
 * Tahap 5): create/addLine Draft tetap boleh merakit attachment
 * Draft untuk persiapan, tetapi setiap attachment baris wajib
 * Submitted/Approved (DocumentAttachmentService::satisfiesGate)
 * pada saat send — selain itu send ditolak
 * TRANSMITTAL_ATTACHMENT_NOT_USABLE. Attachment tanpa proyek
 * (project_id null) mengikuti bunyi brief: lolos pemeriksaan
 * proyek.
 *
 * Baris hanya dapat ditambah/dihapus selama header Draft
 * (`TRANSMITTAL_NOT_DRAFT`). removeLine memakai forceDelete
 * baris line (ruling C-14, preseden
 * ScheduleService::removeDependency) agar unique
 * (transmittal_id, attachment_id) tidak tabrakan saat attachment
 * yang sama ditambahkan ulang sesudah dihapus dari draft yang
 * sama; header tetap soft-delete. Pembuatan/penghapusan baris
 * adalah bagian dari pembuatan/pengubahan draft, bukan audit
 * tersendiri: audit generik baris ditekan di service ini
 * sehingga satu transisi transmittal tetap satu baris audit.
 *
 * send hanya dari Draft, wajib ≥ 1 baris
 * (`TRANSMITTAL_NO_LINES`), dan setiap attachment baris wajib
 * lolos gerbang Submitted/Approved
 * (`TRANSMITTAL_ATTACHMENT_NOT_USABLE`); confirmReceipt hanya
 * dari Sent.
 * Pelanggaran status transisi memakai
 * `TRANSMITTAL_INVALID_TRANSITION`. Setiap transisi menulis
 * tepat satu baris audit manual (event `sent`/`received`,
 * ruling C-13) dengan audit generik observer ditekan lewat
 * suppressNextAuditLog() — pola transisi Tahap 1/2. Penerima
 * konfirmasi adalah aktor terautentikasi yang menekan aksi:
 * received_at/received_by selalu dari aktor itu, bukan payload
 * bebas.
 *
 * Mutator addLine/removeLine/send/confirmReceipt konkuren-aman
 * (fix round 1, pola DocumentAttachmentService::lockAttachment):
 * di awal DB::transaction masing-masing, header dimuat ulang
 * dengan lockForUpdate dan seluruh cek otoritatif
 * (scope/Closed/status/duplikat/jumlah baris, dan khusus send:
 * gerbang status attachment) dijalankan ulang
 * pada instance terkunci sebelum mutasi+audit ditulis. Cek
 * pra-transaksi yang murah tetap ada sebagai fast-fail dengan
 * urutan exception yang sama, tetapi tidak pernah menjadi
 * keputusan akhir — tanpa kunci ini dua request konkuren dapat
 * sama-sama lolos cek status (audit ganda, received_by tertimpa,
 * baris menyelip sesudah Sent, duplikat menjadi QueryException).
 * Baris line pada removeLine juga dimuat di dalam transaksi
 * terkunci header yang sama. Khusus send, seluruh attachment
 * berbeda yang dirujuk baris ikut dikunci terurut id naik sesudah
 * header (urutan kanonis header -> attachment; transisi attachment
 * lewat service pemiliknya hanya mengunci attachment itu sendiri,
 * tidak pernah header transmittal, sehingga tidak ada urutan
 * terbalik terhadap jalur itu) dan gerbang otoritatif berjalan
 * pada instance terkunci tersebut.
 *
 * Proyek Closed read-only: assertProjectNotClosed di setiap
 * titik masuk mutasi (create sebelum alokasi nomor; addLine,
 * removeLine, send, confirmReceipt sebelum tulis apa pun).
 * Permission adalah gerbang policy/resource; scope aktor di
 * sini selalu withinScope strict terhadap proyek/header.
 */
class DocumentTransmittalService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly DocumentAttachmentService $attachmentService,
    ) {}

    /**
     * Buat transmittal Draft untuk proyek, termasuk baris awal
     * dari `attachment_ids` (list<int>) bila diberikan.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE | TRANSMITTAL_ATTACHMENT_CROSS_PROJECT | TRANSMITTAL_ATTACHMENT_DUPLICATE
     * @throws ModelNotFoundException Bila proyek atau attachment baris awal tidak ada/terarsip
     * @throws ValidationException Bila field wajib tidak valid
     */
    public function create(array $data, User $actor): DocumentTransmittal
    {
        $project = $this->resolveProjectForCreate($data, $actor);
        $this->assertProjectNotClosed($project);

        $partyNames = $this->resolvePartyNames($data);
        $notes = $this->normalizeNullableText($data['notes'] ?? null);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Seluruh pemeriksaan baris awal SEBELUM nomor dialokasikan:
        // kegagalan validasi tidak membakar nomor (P-12).
        $attachments = $this->resolveInitialAttachments(
            $data['attachment_ids'] ?? [],
            $companyId,
            (int) $project->id,
        );

        // Nomor dialokasikan SEBELUM transaksi pembuatan dibuka (P-12).
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'transmittal',
            ),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'number' => $number,
            'sender_name' => $partyNames['sender_name'],
            'recipient_name' => $partyNames['recipient_name'],
            'notes' => $notes,
            'status' => DocumentTransmittal::STATUS_DRAFT,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($attributes, $attachments): DocumentTransmittal {
                return DB::transaction(static function () use ($attributes, $attachments): DocumentTransmittal {
                    $transmittal = DocumentTransmittal::create($attributes);

                    foreach ($attachments as $attachment) {
                        $line = new DocumentTransmittalLine([
                            'company_id' => (int) $transmittal->company_id,
                            'branch_id' => $transmittal->branch_id !== null ? (int) $transmittal->branch_id : null,
                            'document_transmittal_id' => (int) $transmittal->id,
                            'document_attachment_id' => (int) $attachment->id,
                        ]);
                        // Baris adalah bagian pembuatan transmittal,
                        // bukan perubahan bisnis tersendiri.
                        $line->suppressNextAuditLog();
                        $line->save();
                    }

                    return $transmittal;
                });
            },
        );
    }

    /**
     * Tambah satu baris (referensi attachment existing) pada
     * transmittal Draft.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | TRANSMITTAL_NOT_DRAFT | TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE | TRANSMITTAL_ATTACHMENT_CROSS_PROJECT | TRANSMITTAL_ATTACHMENT_DUPLICATE
     * @throws ModelNotFoundException Bila header atau attachment tidak ada/terarsip
     */
    public function addLine(int $transmittalId, int $attachmentId, User $actor, ?string $notes = null): DocumentTransmittalLine
    {
        $transmittal = $this->findTransmittal($transmittalId);
        $this->assertWithinStrictScope($actor, $transmittal);
        $this->assertProjectNotClosed($this->findProject((int) $transmittal->project_id));
        $this->assertDraft($transmittal);

        $attachment = $this->findAttachmentForLine($attachmentId);
        $this->assertAttachmentBelongsToTransmittal(
            $attachment,
            (int) $transmittal->company_id,
            (int) $transmittal->project_id,
        );
        $this->assertAttachmentNotAlreadyLined((int) $transmittal->id, $attachmentId);

        $normalizedNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        return $this->companyContext->runWith(
            (int) $transmittal->company_id,
            $transmittal->branch_id !== null ? (int) $transmittal->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($transmittalId, $attachment, $attachmentId, $actor, $normalizedNotes): DocumentTransmittalLine {
                return DB::transaction(function () use ($transmittalId, $attachment, $attachmentId, $actor, $normalizedNotes): DocumentTransmittalLine {
                    // Keputusan otoritatif pada instance terkunci:
                    // request konkuren yang mengubah status/duplikat
                    // sesudah fast-fail di atas terlihat di sini.
                    $locked = $this->lockTransmittal($transmittalId);
                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);
                    $this->assertAttachmentBelongsToTransmittal(
                        $attachment,
                        (int) $locked->company_id,
                        (int) $locked->project_id,
                    );
                    $this->assertAttachmentNotAlreadyLined((int) $locked->id, $attachmentId);

                    $line = new DocumentTransmittalLine([
                        'company_id' => (int) $locked->company_id,
                        'branch_id' => $locked->branch_id !== null ? (int) $locked->branch_id : null,
                        'document_transmittal_id' => (int) $locked->id,
                        'document_attachment_id' => $attachmentId,
                        'notes' => $normalizedNotes,
                    ]);
                    $line->suppressNextAuditLog();
                    $line->save();

                    return $line;
                });
            },
        );
    }

    /**
     * Hapus satu baris dari transmittal Draft. Baris dihapus fisik
     * (forceDelete, ruling C-14) agar attachment yang sama bebas
     * ditambahkan ulang; attachment induk tidak tersentuh.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header induk
     * @throws DomainException PROJECT_CLOSED | TRANSMITTAL_NOT_DRAFT
     * @throws ModelNotFoundException Bila baris/header tidak ada/terarsip
     */
    public function removeLine(int $lineId, User $actor): void
    {
        $line = DocumentTransmittalLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($lineId);
        $transmittal = $this->findTransmittal((int) $line->document_transmittal_id);

        $this->assertWithinStrictScope($actor, $transmittal);
        $this->assertProjectNotClosed($this->findProject((int) $transmittal->project_id));
        $this->assertDraft($transmittal);

        $this->companyContext->runWith(
            (int) $transmittal->company_id,
            $transmittal->branch_id !== null ? (int) $transmittal->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            function () use ($lineId, $actor): void {
                DB::transaction(function () use ($lineId, $actor): void {
                    // Baris dan header dimuat ulang di dalam transaksi
                    // terkunci yang sama: cek otoritatif berjalan pada
                    // header terkunci, dan baris yang dihapus adalah
                    // baris milik header terkunci itu (bukan milik
                    // transmittal lain).
                    $lockedLine = DocumentTransmittalLine::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->findOrFail($lineId);
                    $locked = $this->lockTransmittal((int) $lockedLine->document_transmittal_id);

                    $this->assertWithinStrictScope($actor, $locked);
                    $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));
                    $this->assertDraft($locked);

                    $lockedLine->suppressNextAuditLog();
                    $lockedLine->forceDelete();
                });
            },
        );
    }

    /**
     * Kirim transmittal: Draft -> Sent (+sent_at), tepat satu
     * baris audit manual event `sent`. Baris membeku sesudah ini.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | TRANSMITTAL_INVALID_TRANSITION | TRANSMITTAL_NO_LINES | TRANSMITTAL_ATTACHMENT_NOT_USABLE
     * @throws ModelNotFoundException Bila header atau attachment baris tidak ada/terarsip
     */
    public function send(int $transmittalId, User $actor): DocumentTransmittal
    {
        $transmittal = $this->findTransmittal($transmittalId);
        $this->assertWithinStrictScope($actor, $transmittal);
        $this->assertProjectNotClosed($this->findProject((int) $transmittal->project_id));

        if ($transmittal->status !== DocumentTransmittal::STATUS_DRAFT) {
            throw new DomainException('TRANSMITTAL_INVALID_TRANSITION');
        }

        if ($transmittal->lines()->count() < 1) {
            throw new DomainException('TRANSMITTAL_NO_LINES');
        }

        // Fast-fail gerbang attachment sebelum transaksi dibuka;
        // keputusan akhir tetap cek otoritatif di dalam transaksi.
        $this->assertAllLinesGateUsable($transmittal);

        $actorId = (int) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($transmittalId, $actor, $actorId): DocumentTransmittal {
            // Muat ulang header terkunci dan jalankan ulang cek
            // otoritatif: send konkuren kedua gagal di sini, bukan
            // menulis audit `sent` ganda.
            $locked = $this->lockTransmittal($transmittalId);
            $this->assertWithinStrictScope($actor, $locked);
            $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));

            if ($locked->status !== DocumentTransmittal::STATUS_DRAFT) {
                throw new DomainException('TRANSMITTAL_INVALID_TRANSITION');
            }

            if ($locked->lines()->count() < 1) {
                throw new DomainException('TRANSMITTAL_NO_LINES');
            }

            // Kunci seluruh attachment baris terurut id naik
            // sesudah header terkunci (urutan kanonis
            // header -> attachment), lalu gerbang otoritatif pada
            // instance terkunci itu: perubahan status attachment
            // sesudah fast-fail di atas (mis. Submitted ->
            // Rejected) tetap terlihat di sini dan tidak dapat
            // berubah lagi selama transaksi ini berjalan.
            $lockedAttachments = $this->lockLineAttachments($locked);
            $this->assertAllLinesGateUsable($locked, $lockedAttachments);

            $beforeStatus = (string) $locked->status;

            $locked->status = DocumentTransmittal::STATUS_SENT;
            $locked->sent_at = now();
            $locked->suppressNextAuditLog();
            $locked->save();

            $this->writeAudit($locked, 'sent', ['status' => $beforeStatus], [
                'status' => DocumentTransmittal::STATUS_SENT,
                'sent_at' => $locked->sent_at->format('Y-m-d H:i:s'),
            ], $actorId);

            return $locked;
        });
    }

    /**
     * Konfirmasi penerimaan: Sent -> Received (+received_at,
     * +received_by aktor penerima), tepat satu baris audit manual
     * event `received`. Konfirmasi kedua ditolak sebagai transisi
     * tidak valid.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict header
     * @throws DomainException PROJECT_CLOSED | TRANSMITTAL_INVALID_TRANSITION
     * @throws ModelNotFoundException Bila header tidak ada/terarsip
     */
    public function confirmReceipt(int $transmittalId, User $actor): DocumentTransmittal
    {
        $transmittal = $this->findTransmittal($transmittalId);
        $this->assertWithinStrictScope($actor, $transmittal);
        $this->assertProjectNotClosed($this->findProject((int) $transmittal->project_id));

        if ($transmittal->status !== DocumentTransmittal::STATUS_SENT) {
            throw new DomainException('TRANSMITTAL_INVALID_TRANSITION');
        }

        $actorId = (int) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($transmittalId, $actor, $actorId): DocumentTransmittal {
            // Muat ulang header terkunci dan jalankan ulang cek
            // otoritatif: konfirmasi konkuren kedua gagal di sini,
            // sehingga received_by/at penulis pertama tidak tertimpa
            // dan audit `received` tidak ganda.
            $locked = $this->lockTransmittal($transmittalId);
            $this->assertWithinStrictScope($actor, $locked);
            $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));

            if ($locked->status !== DocumentTransmittal::STATUS_SENT) {
                throw new DomainException('TRANSMITTAL_INVALID_TRANSITION');
            }

            $beforeStatus = (string) $locked->status;

            $locked->status = DocumentTransmittal::STATUS_RECEIVED;
            $locked->received_at = now();
            $locked->received_by = $actorId;
            $locked->suppressNextAuditLog();
            $locked->save();

            $this->writeAudit($locked, 'received', ['status' => $beforeStatus], [
                'status' => DocumentTransmittal::STATUS_RECEIVED,
                'received_at' => $locked->received_at->format('Y-m-d H:i:s'),
                'received_by' => $actorId,
            ], $actorId);

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveProjectForCreate(array $data, User $actor): Project
    {
        if (! array_key_exists('project_id', $data) || $data['project_id'] === null || $data['project_id'] === '') {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib diisi.'],
            ]);
        }

        // Lookup tanpa global scope konteks ambient: keputusan scope
        // diambil withinScope terhadap aktor eksplisit di sini.
        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail((int) $data['project_id']);

        $this->assertWithinStrictScope($actor, $project);

        return $project;
    }

    /**
     * Nama pengirim/penerima wajib non-kosong setelah trim; kedua
     * field diperiksa sekaligus agar error form lengkap.
     *
     * @param  array<string, mixed>  $data
     * @return array{sender_name: string, recipient_name: string}
     */
    private function resolvePartyNames(array $data): array
    {
        $senderName = trim((string) ($data['sender_name'] ?? ''));
        $recipientName = trim((string) ($data['recipient_name'] ?? ''));

        $errors = [];

        if ($senderName === '') {
            $errors['sender_name'] = ['Pengirim wajib diisi.'];
        }

        if ($recipientName === '') {
            $errors['recipient_name'] = ['Penerima wajib diisi.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'sender_name' => $senderName,
            'recipient_name' => $recipientName,
        ];
    }

    /**
     * Validasi daftar attachment awal create: setiap id ditemukan
     * (findOrFail, ruling C-15), se-company, tidak lintas proyek,
     * dan tidak duplikat di dalam daftar itu sendiri.
     *
     * @return list<DocumentAttachment>
     *
     * @throws DomainException TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE | TRANSMITTAL_ATTACHMENT_CROSS_PROJECT | TRANSMITTAL_ATTACHMENT_DUPLICATE
     * @throws ModelNotFoundException Bila attachment tidak ada
     * @throws ValidationException Bila attachment_ids bukan daftar id numerik
     */
    private function resolveInitialAttachments(mixed $rawIds, int $companyId, int $projectId): array
    {
        if ($rawIds === null || $rawIds === '') {
            return [];
        }

        if (! is_array($rawIds)) {
            throw ValidationException::withMessages([
                'attachment_ids' => ['Lampiran awal tidak valid.'],
            ]);
        }

        $attachments = [];
        $seenIds = [];

        foreach (array_values($rawIds) as $rawId) {
            // Create page meneruskan list<int>; item repeater mentah
            // (array ber-kunci attachment_id) diterima defensif
            // dengan makna yang sama.
            if (is_array($rawId)) {
                $rawId = $rawId['attachment_id'] ?? $rawId['document_attachment_id'] ?? null;
            }

            if ($rawId === null || $rawId === '' || ! is_numeric($rawId)) {
                throw ValidationException::withMessages([
                    'attachment_ids' => ['Lampiran awal tidak valid.'],
                ]);
            }

            $attachmentId = (int) $rawId;

            if (isset($seenIds[$attachmentId])) {
                throw new DomainException('TRANSMITTAL_ATTACHMENT_DUPLICATE');
            }

            $seenIds[$attachmentId] = true;

            $attachment = $this->findAttachmentForLine($attachmentId);
            $this->assertAttachmentBelongsToTransmittal($attachment, $companyId, $projectId);

            $attachments[] = $attachment;
        }

        return $attachments;
    }

    private function findAttachmentForLine(int $attachmentId): DocumentAttachment
    {
        // Tanpa kode domain baru untuk attachment tak ditemukan:
        // findOrFail pola existing (ruling C-15).
        /** @var DocumentAttachment */
        return DocumentAttachment::query()
            ->withoutGlobalScopes()
            ->findOrFail($attachmentId);
    }

    /**
     * Pemeriksaan baris yang dipakai create dan addLine: company
     * attachment wajib sama dengan company transmittal, dan
     * attachment berproyek wajib seproyek dengan transmittal.
     * Attachment tanpa proyek lolos pemeriksaan proyek sesuai
     * bunyi brief.
     *
     * @throws DomainException TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE | TRANSMITTAL_ATTACHMENT_CROSS_PROJECT
     */
    private function assertAttachmentBelongsToTransmittal(DocumentAttachment $attachment, int $companyId, int $projectId): void
    {
        if ((int) $attachment->company_id !== $companyId) {
            throw new DomainException('TRANSMITTAL_ATTACHMENT_OUT_OF_SCOPE');
        }

        if ($attachment->project_id !== null && (int) $attachment->project_id !== $projectId) {
            throw new DomainException('TRANSMITTAL_ATTACHMENT_CROSS_PROJECT');
        }
    }

    /**
     * @throws DomainException TRANSMITTAL_ATTACHMENT_DUPLICATE
     */
    private function assertAttachmentNotAlreadyLined(int $transmittalId, int $attachmentId): void
    {
        // withoutGlobalScopes ikut melihat baris terarsip: unique DB
        // pasangan itu permanen termasuk baris terarsip, jadi baris
        // terarsip pun tetap menghalangi penambahan ulang sebagai
        // duplikat (bukan QueryException DB).
        $exists = DocumentTransmittalLine::query()
            ->withoutGlobalScopes()
            ->where('document_transmittal_id', $transmittalId)
            ->where('document_attachment_id', $attachmentId)
            ->exists();

        if ($exists) {
            throw new DomainException('TRANSMITTAL_ATTACHMENT_DUPLICATE');
        }
    }

    /**
     * @throws DomainException TRANSMITTAL_NOT_DRAFT
     */
    private function assertDraft(DocumentTransmittal $transmittal): void
    {
        if ($transmittal->status !== DocumentTransmittal::STATUS_DRAFT) {
            throw new DomainException('TRANSMITTAL_NOT_DRAFT');
        }
    }

    /**
     * Baris transmittal yang belum terarsip, terurut id.
     *
     * @return Collection<int, DocumentTransmittalLine>
     */
    private function transmittalLines(DocumentTransmittal $transmittal): Collection
    {
        return DocumentTransmittalLine::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('document_transmittal_id', (int) $transmittal->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Gerbang SEND: setiap attachment yang dirujuk baris
     * transmittal wajib Submitted/Approved (satisfiesGate).
     * Attachment dimuat ulang per baris tanpa global scope lewat
     * findAttachmentForLine (findOrFail pola existing: attachment
     * yang hilang/terarsip sejak Draft dibuat gagal fail-closed
     * sebagai ModelNotFoundException, bukan lolos diam-diam).
     *
     * Dipanggil dua kali oleh send(): fast-fail sebelum transaksi
     * (pemuatan tanpa kunci existing) dan otoritatif pada instance
     * terkunci di dalam transaksi ($lockedAttachments dari
     * lockLineAttachments), sehingga perubahan status di antara
     * cek-kirim tidak lolos dan tidak dapat berubah sesudahnya
     * selama transaksi berjalan.
     *
     * @param  ?array<int, DocumentAttachment>  $lockedAttachments  Peta attachment terkunci per id; null mempertahankan pemuatan tanpa kunci (jalur fast-fail)
     *
     * @throws DomainException TRANSMITTAL_ATTACHMENT_NOT_USABLE
     * @throws ModelNotFoundException Bila attachment baris tidak ada/terarsip
     */
    private function assertAllLinesGateUsable(DocumentTransmittal $transmittal, ?array $lockedAttachments = null): void
    {
        foreach ($this->transmittalLines($transmittal) as $line) {
            $attachmentId = (int) $line->document_attachment_id;

            if ($lockedAttachments !== null) {
                $attachment = $lockedAttachments[$attachmentId] ?? null;

                if ($attachment === null) {
                    // Peta terkunci dibangun dari baris yang sama
                    // dalam transaksi yang sama; ketiadaan berarti
                    // attachment hilang/terarsip -> fail-closed
                    // ModelNotFoundException (pola findAttachmentForLine).
                    throw new ModelNotFoundException(
                        "Attachment baris transmittal {$attachmentId} tidak ditemukan.",
                    );
                }
            } else {
                $attachment = $this->findAttachmentForLine($attachmentId);
            }

            if (! $this->attachmentService->satisfiesGate($attachment)) {
                throw new DomainException('TRANSMITTAL_ATTACHMENT_NOT_USABLE');
            }
        }
    }

    /**
     * Kunci seluruh attachment berbeda yang dirujuk baris
     * transmittal ini, terurut document_attachment_id naik (urutan
     * kanonis header transmittal -> attachment). Wajib dipanggil
     * di dalam DB::transaction sesudah header terkunci; pola
     * DocumentAttachmentService::lockAttachment existing persis
     * (withoutGlobalScopes + lockForUpdate + findOrFail):
     * attachment yang hilang tetap ModelNotFoundException
     * fail-closed. Tabel document_attachments tidak memakai
     * soft-delete (tidak ada kolom deleted_at), jadi tidak ada
     * filter whereNull deleted_at di sini.
     *
     * @return array<int, DocumentAttachment>
     *
     * @throws ModelNotFoundException Bila attachment baris hilang
     */
    private function lockLineAttachments(DocumentTransmittal $transmittal): array
    {
        $seenIds = [];

        foreach ($this->transmittalLines($transmittal) as $line) {
            $seenIds[(int) $line->document_attachment_id] = true;
        }

        $attachmentIds = array_keys($seenIds);
        sort($attachmentIds, SORT_NUMERIC);

        $locked = [];

        foreach ($attachmentIds as $attachmentId) {
            /** @var DocumentAttachment $attachment */
            $attachment = DocumentAttachment::query()
                ->withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($attachmentId);

            $locked[$attachmentId] = $attachment;
        }

        return $locked;
    }

    private function findTransmittal(int $transmittalId): DocumentTransmittal
    {
        return DocumentTransmittal::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($transmittalId);
    }

    /**
     * Ambil satu header terkunci untuk mutator transisi konkuren-
     * aman (pola DocumentAttachmentService::lockAttachment).
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockTransmittal(int $transmittalId): DocumentTransmittal
    {
        /** @var DocumentTransmittal */
        return DocumentTransmittal::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($transmittalId);
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient: hanya
        // dibaca statusnya oleh AssertsProjectNotClosed.
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch transmittal.');
        }
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * Tulis satu baris audit domain yang ter-scope company/branch
     * header dan beraktor $actorId, apa pun CompanyContext
     * pemanggil saat ini (pola DocumentAttachmentService).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(DocumentTransmittal $transmittal, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $transmittal->company_id,
            $transmittal->branch_id !== null ? (int) $transmittal->branch_id : null,
            $actorId,
            function () use ($transmittal, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    DocumentTransmittal::class,
                    (int) $transmittal->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
