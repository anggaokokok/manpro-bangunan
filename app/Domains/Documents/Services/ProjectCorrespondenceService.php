<?php

namespace App\Domains\Documents\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah register korespondensi dan
 * transisi lifecycle-nya: Registered -> Archived.
 *
 * Keputusan penomoran (spec §5.6, dinyatakan eksplisit): penomoran
 * otomatis berlaku untuk dokumen yang diterbitkan builder sendiri.
 * Surat KELUAR karena itu mendapat nomor dari DocumentNumberService
 * tipe `correspondence` — dialokasikan sesudah seluruh validasi,
 * sebelum transaksi penulis dibuka (protokol P-12, pola
 * DocumentTransmittalService::create) — dan input `number` dari
 * form diabaikan untuk arah ini. Surat MASUK membawa nomor agenda
 * pengirim eksternal yang merupakan fakta di luar kendali sistem:
 * nomor itu manual (wajib diisi di create, disimpan apa adanya,
 * dijaga unik per company+proyek+arah oleh unique komposit di DB).
 * Memaksakan numbering service pada surat masuk akan mengarang
 * nomor yang tidak ada pada surat fisiknya; memaksakan manual pada
 * surat keluar membuka celah nomor agenda internal yang
 * kosong/duplikat. Kegagalan validasi tidak membakar nomor
 * (termasuk arah masuk yang tidak pernah menyentuh numbering).
 *
 * Duplikat nomor masuk pada jalur SERVICE langsung tetap ditolak
 * fail-closed oleh unique DB (QueryException) sesuai brief; jalur
 * UI memetakan penolakan itu menjadi ValidationException field
 * `number` di layer resource (ruling C-17) — kontrak service tidak
 * diubah demi UI.
 *
 * Pihak surat adalah teks bebas sender_name/recipient_name
 * (preseden TenderParticipant) — service ini tidak mewajibkan
 * master supplier/client untuk pihak surat. Service ini tidak
 * memiliki approval chain (verifikasi §5.3) dan tidak memanggil
 * ApprovalService. Proyek Closed read-only: assertProjectNotClosed
 * di setiap titik masuk mutasi (create sebelum alokasi nomor;
 * attachLetter sebelum storeFile; archive sebelum tulis apa pun).
 * Permission adalah gerbang policy/resource; scope aktor di sini
 * selalu withinScope strict terhadap proyek/record.
 *
 * Lampiran surat menempel lewat jalur canonical
 * DocumentAttachmentService::storeFile/attach Task 1/2 (path
 * kanonis tervalidasi, kunci kanonis dibersihkan bila attach()
 * gagal sesudah store) — tidak ada jalur upload kedua. Hasil
 * attachment Draft; lifecycle submit/approval mengikuti attachment
 * existing bila diperlukan. Penempelan baru hanya pada surat
 * Registered: surat Archived ditolak fail-closed sebagai
 * CORRESPONDENCE_NOT_REGISTERED.
 */
class ProjectCorrespondenceService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly DocumentAttachmentService $attachmentService,
    ) {}

    /**
     * Daftarkan satu surat masuk/keluar pada proyek: validasi tanpa
     * tulis terlebih dahulu, lalu khusus surat keluar nomor
     * dialokasikan dari DocumentNumberService sebelum satu
     * transaksi pembuatan record Registered dibuka.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila field wajib tidak valid (direction/subject/letter_date/pihak/nomor masuk)
     * @throws QueryException Bila nomor manual surat masuk duplikat komposit (unique DB, jalur service langsung)
     */
    public function create(array $data, User $actor): ProjectCorrespondence
    {
        $project = $this->resolveProjectForCreate($data, $actor);
        $this->assertProjectNotClosed($project);

        $fields = $this->resolveCreateFields($data);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Nomor surat keluar dialokasikan SEBELUM transaksi penulis
        // dibuka (P-12); surat masuk tidak pernah menyentuh numbering.
        $allocatedNumber = null;

        if ($fields['direction'] === ProjectCorrespondence::DIRECTION_OUTGOING) {
            $allocatedNumber = $this->companyContext->runWith(
                $companyId,
                $branchId,
                $actorId,
                fn (): string => $this->documentNumberService->next(
                    $companyId,
                    $branchId,
                    (string) $project->code,
                    'correspondence',
                ),
            );
        }

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'direction' => $fields['direction'],
            'number' => $allocatedNumber ?? $fields['number'],
            'letter_date' => $fields['letter_date'],
            'sender_name' => $fields['sender_name'],
            'recipient_name' => $fields['recipient_name'],
            'subject' => $fields['subject'],
            'status' => ProjectCorrespondence::STATUS_REGISTERED,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($attributes): ProjectCorrespondence {
                return DB::transaction(static fn (): ProjectCorrespondence => ProjectCorrespondence::create($attributes));
            },
        );
    }

    /**
     * Tempel berkas surat pada register Registered lewat jalur
     * canonical storeFile() -> attach() bertipe
     * `correspondence_letter`; issuer lampiran adalah pihak surat
     * (sender_name ?? recipient_name). Hasil attachment Draft.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict record
     * @throws DomainException PROJECT_CLOSED | CORRESPONDENCE_NOT_REGISTERED
     * @throws ModelNotFoundException Bila record/proyek tidak ada/terarsip
     */
    public function attachLetter(int $correspondenceId, UploadedFile $file, User $actor): DocumentAttachment
    {
        $correspondence = $this->findCorrespondence($correspondenceId);
        $this->assertWithinStrictScope($actor, $correspondence);
        $project = $this->findProject((int) $correspondence->project_id);

        // Closed sebelum pemeriksaan status (pola Task 4, ruling
        // C-21): proyek Closed selalu ditolak sebagai PROJECT_CLOSED
        // apa pun status suratnya, sebelum file disimpan apa pun.
        $this->assertProjectNotClosed($project);

        if ($correspondence->status !== ProjectCorrespondence::STATUS_REGISTERED) {
            throw new DomainException('CORRESPONDENCE_NOT_REGISTERED');
        }

        $companyId = (int) $correspondence->company_id;
        $branchId = $correspondence->branch_id !== null ? (int) $correspondence->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $issuer = $correspondence->sender_name ?? $correspondence->recipient_name;

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($correspondence, $file, $companyId, $branchId, $actorId, $issuer, $project): DocumentAttachment {
                $filePath = $this->attachmentService->storeFile($file, $companyId);

                // Kegagalan attach() sesudah kunci kanonis lahir
                // membersihkan kunci itu lalu meneruskan exception
                // asli, agar tidak ada objek yatim (pola Task 2).
                try {
                    return $this->attachmentService->attach(
                        ProjectCorrespondence::class,
                        (int) $correspondence->id,
                        'correspondence_letter',
                        $filePath,
                        $actorId,
                        $issuer,
                        (string) $project->code,
                        $branchId,
                        (int) $correspondence->project_id,
                    );
                } catch (\Throwable $e) {
                    Storage::disk('s3')->delete($filePath);

                    throw $e;
                }
            },
        );
    }

    /**
     * Arsipkan surat: Registered -> Archived, tepat satu baris
     * audit manual ber-event domain `archived`.
     *
     * @throws AuthorizationException Bila aktor di luar scope strict record
     * @throws DomainException PROJECT_CLOSED | CORRESPONDENCE_INVALID_TRANSITION
     * @throws ModelNotFoundException Bila record/proyek tidak ada/terarsip
     */
    public function archive(int $correspondenceId, User $actor): ProjectCorrespondence
    {
        $correspondence = $this->findCorrespondence($correspondenceId);
        $this->assertWithinStrictScope($actor, $correspondence);
        $this->assertProjectNotClosed($this->findProject((int) $correspondence->project_id));

        if ($correspondence->status !== ProjectCorrespondence::STATUS_REGISTERED) {
            throw new DomainException('CORRESPONDENCE_INVALID_TRANSITION');
        }

        $actorId = (int) $actor->getAuthIdentifier();

        return DB::transaction(function () use ($correspondenceId, $actor, $actorId): ProjectCorrespondence {
            // Muat ulang record terkunci dan jalankan ulang cek
            // otoritatif (pola mutator transmittal): arsip konkuren
            // kedua gagal di sini, bukan menulis audit ganda.
            $locked = $this->lockCorrespondence($correspondenceId);
            $this->assertWithinStrictScope($actor, $locked);
            $this->assertProjectNotClosed($this->findProject((int) $locked->project_id));

            if ($locked->status !== ProjectCorrespondence::STATUS_REGISTERED) {
                throw new DomainException('CORRESPONDENCE_INVALID_TRANSITION');
            }

            $beforeStatus = (string) $locked->status;

            $locked->status = ProjectCorrespondence::STATUS_ARCHIVED;
            $locked->suppressNextAuditLog();
            $locked->save();

            $this->writeAudit($locked, 'archived', ['status' => $beforeStatus], [
                'status' => ProjectCorrespondence::STATUS_ARCHIVED,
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
     * Validasi field create tanpa menulis apa pun; seluruh error
     * field yang terdeteksi dilaporkan sekaligus. Nomor input
     * hanya dipakai untuk arah masuk — untuk arah keluar nilai itu
     * diabaikan dan nomor dialokasikan service di create().
     *
     * @param  array<string, mixed>  $data
     * @return array{direction: string, number: ?string, letter_date: string, sender_name: ?string, recipient_name: ?string, subject: string}
     *
     * @throws ValidationException Bila field wajib tidak valid
     */
    private function resolveCreateFields(array $data): array
    {
        $direction = trim((string) ($data['direction'] ?? ''));
        $subject = trim((string) ($data['subject'] ?? ''));
        $letterDate = $this->resolveLetterDate($data['letter_date'] ?? null);
        $senderName = $this->normalizeNullableText($data['sender_name'] ?? null);
        $recipientName = $this->normalizeNullableText($data['recipient_name'] ?? null);
        $number = $this->normalizeNullableText($data['number'] ?? null);

        $errors = [];

        if (! in_array($direction, [ProjectCorrespondence::DIRECTION_INCOMING, ProjectCorrespondence::DIRECTION_OUTGOING], true)) {
            $errors['direction'] = ['Arah surat tidak valid. Pilihan: Incoming, Outgoing.'];
        }

        if ($subject === '') {
            $errors['subject'] = ['Perihal wajib diisi.'];
        }

        if ($letterDate === null) {
            $errors['letter_date'] = ['Tanggal surat wajib diisi dengan format tanggal yang valid.'];
        }

        if ($direction === ProjectCorrespondence::DIRECTION_INCOMING) {
            if ($senderName === null) {
                $errors['sender_name'] = ['Pengirim surat masuk wajib diisi.'];
            }

            if ($number === null) {
                $errors['number'] = ['Nomor agenda surat masuk wajib diisi.'];
            }
        }

        if ($direction === ProjectCorrespondence::DIRECTION_OUTGOING && $recipientName === null) {
            $errors['recipient_name'] = ['Penerima surat keluar wajib diisi.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'direction' => $direction,
            'number' => $number,
            'letter_date' => (string) $letterDate,
            'sender_name' => $senderName,
            'recipient_name' => $recipientName,
            'subject' => $subject,
        ];
    }

    /**
     * Normalisasi tanggal surat ke format Y-m-d; menerima instance
     * tanggal dan string tanggal (DatePicker Filament mengirim
     * Y-m-d). String lain ditolak sebagai tidak valid.
     */
    private function resolveLetterDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        $dateOnly = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

        if ($dateOnly !== false && $dateOnly->format('Y-m-d') === $trimmed) {
            return $trimmed;
        }

        $dateTime = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $trimmed);

        return $dateTime !== false ? $dateTime->format('Y-m-d') : null;
    }

    private function findCorrespondence(int $correspondenceId): ProjectCorrespondence
    {
        return ProjectCorrespondence::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($correspondenceId);
    }

    /**
     * Ambil satu record terkunci untuk transisi konkuren-aman.
     * Wajib dipanggil di dalam DB::transaction.
     */
    private function lockCorrespondence(int $correspondenceId): ProjectCorrespondence
    {
        /** @var ProjectCorrespondence */
        return ProjectCorrespondence::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->findOrFail($correspondenceId);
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
            throw new AuthorizationException('Aktor berada di luar scope company/branch surat.');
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
     * record dan beraktor $actorId, apa pun CompanyContext
     * pemanggil saat ini (pola DocumentTransmittalService).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(ProjectCorrespondence $correspondence, string $event, array $before, array $after, int $actorId): void
    {
        $this->companyContext->runWith(
            (int) $correspondence->company_id,
            $correspondence->branch_id !== null ? (int) $correspondence->branch_id : null,
            $actorId,
            function () use ($correspondence, $event, $before, $after, $actorId): void {
                $this->auditLogger->log(
                    $event,
                    ProjectCorrespondence::class,
                    (int) $correspondence->id,
                    $before,
                    $after,
                    $actorId,
                );
            },
        );
    }
}
