<?php

namespace App\Domains\Platform\Approvals\Services;

use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Models\ApprovalStep;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\BranchScope;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mesin persetujuan terkonfigurasi untuk semua gate (Task 8).
 *
 * Urutan pemeriksaan approve/reject yang dikunci (Review Focus #1,
 * ruling P-26): (1) request masih Pending; (2) aktor bukan
 * submitted_by — diperiksa SEBELUM peran, sehingga pembuat tidak
 * pernah bisa menyetujui walau berperan dalam rantai, termasuk
 * lewat delegasi atas nama maker; (3) scope company/branch aktor
 * terhadap request (ChecksCompanyBranch) — di service ini, bukan
 * hanya policy Filament, dan delegasi tidak melewatinya; (4) aktor
 * memiliki peran snapshot step berjalan atau delegasi aktif atas
 * peran itu, selain itu AuthorizationException.
 *
 * Satu baris audit per transisi per subjek (P-09): perubahan step
 * dan request menekan baris generik observer
 * (suppressNextAuditLog pada instance yang sama) lalu menulis tepat
 * satu baris audit domain lewat AuditLogger manual yang ter-scope
 * company/branch request (runWith, pola Task 7) dengan aktor
 * eksplisit. Transisi final subjek DocumentAttachment dipanggil
 * hanya melalui service publik pemiliknya di sini (spec §11.2) —
 * markApproved/reject lampiran tidak lagi memiliki jalur langsung
 * dari resource Filament (P-17).
 */
class ApprovalService
{
    use ChecksCompanyBranch;

    public function __construct(
        private readonly ApprovalConfigService $configService,
        private readonly ApprovalDelegationService $delegationService,
        private readonly DocumentAttachmentService $attachmentService,
        private readonly AuditLogger $auditLogger,
        private readonly CompanyContext $companyContext,
        private readonly ApprovalSubjectHandlerRegistry $subjectHandlerRegistry,
    ) {}

    /**
     * Buat pengajuan + snapshot step sejumlah rantai terkonfigurasi
     * untuk scope subjek. Bila subjek DocumentAttachment, statusnya
     * wajib Submitted.
     *
     * @throws DomainException SUBJECT_NOT_SUBMITTED bila subjek lampiran bukan Submitted; APPROVAL_CHAIN_NOT_CONFIGURED bila rantai tidak terkonfigurasi; APPROVAL_ALREADY_PENDING bila sudah ada request Pending untuk pasangan (subject_type, subject_id) yang sama apa pun subject_key-nya
     */
    public function submit(string $subjectType, int $subjectId, string $subjectKey, int $actorId): ApprovalRequest
    {
        $companyId = null;
        $branchId = null;

        if ($subjectType === DocumentAttachment::class) {
            /** @var DocumentAttachment $attachment */
            $attachment = DocumentAttachment::query()->findOrFail($subjectId);

            if ($attachment->status !== DocumentAttachment::STATUS_SUBMITTED) {
                throw new DomainException('SUBJECT_NOT_SUBMITTED');
            }

            $companyId = (int) $attachment->company_id;
            $branchId = $attachment->branch_id !== null ? (int) $attachment->branch_id : null;
        } else {
            [$companyId, $branchId] = $this->resolveNonAttachmentScope($subjectType, $subjectId, $actorId);
        }

        if ($companyId === null) {
            throw new DomainException('APPROVAL_CHAIN_NOT_CONFIGURED');
        }

        $resolvedSteps = $this->configService->resolveSteps($subjectKey, $companyId, $branchId);

        return DB::transaction(function () use ($subjectType, $subjectId, $subjectKey, $actorId, $companyId, $branchId, $resolvedSteps): ApprovalRequest {
            // Kunci baris subjek PALING PERTAMA (Task 8 Tahap 8):
            // menutup phantom dua submit konkuren untuk subjek yang
            // sama — pending-check di bawah mengunci baris Pending
            // yang belum ada pada submit pertama, sehingga tanpa
            // kunci ini dua transaksi konkuren dapat sama-sama
            // membaca "belum ada Pending" lalu sama-sama lahir.
            // Pemanggil yang sudah mengunci subjeknya dalam transaksi
            // yang sama mengunci ulang baris yang sama pada koneksi
            // yang sama (re-entrant), bukan urutan kunci baru.
            $this->lockApprovalSubjectRow($subjectType, $subjectId);

            $alreadyPending = ApprovalRequest::query()
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->where('status', ApprovalRequest::STATUS_PENDING)
                ->lockForUpdate()
                ->exists();

            if ($alreadyPending) {
                throw new DomainException('APPROVAL_ALREADY_PENDING');
            }

            $request = new ApprovalRequest;
            $request->fill([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'subject_key' => $subjectKey,
                'submitted_by' => $actorId,
                'status' => ApprovalRequest::STATUS_PENDING,
                'submitted_at' => now(),
            ]);
            $request->suppressNextAuditLog();
            $request->save();

            foreach ($resolvedSteps as $index => $resolvedStep) {
                $step = new ApprovalStep;
                $step->fill([
                    'approval_request_id' => (int) $request->id,
                    'step_order' => $index + 1,
                    'role_name' => $resolvedStep['role'],
                    'label' => $resolvedStep['label'],
                    'status' => ApprovalStep::STATUS_PENDING,
                ]);
                $step->suppressNextAuditLog();
                $step->save();
            }

            $this->writeAudit(
                $request,
                ApprovalRequest::class,
                (int) $request->id,
                'submitted',
                null,
                [
                    'status' => ApprovalRequest::STATUS_PENDING,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'subject_key' => $subjectKey,
                    'submitted_by' => $actorId,
                ],
                $actorId,
                ['step_roles' => array_column($resolvedSteps, 'role')],
            );

            return $request;
        });
    }

    /**
     * Kunci baris subjek approval untuk submit (Task 8 Tahap 8).
     * Wajib dipanggil di dalam DB::transaction sebagai kunci pertama:
     * dua submit konkuren untuk subjek yang sama terserialisasi pada
     * baris subjek yang selalu ada sebelum pengajuan pertama boleh
     * lahir. Hasil query hanya untuk efek kunci; subjek hilang
     * (null) → lanjut tanpa kunci agar perilaku existing untuk
     * subjek hilang persis dipertahankan (scope/chain error existing
     * yang menentukan, bukan ModelNotFound baru). Tipe subjek bukan
     * subclass Model → tanpa kunci (jalur non-model existing).
     */
    private function lockApprovalSubjectRow(string $subjectType, int $subjectId): void
    {
        if (! is_subclass_of($subjectType, Model::class)) {
            return;
        }

        $subjectType::query()->withoutGlobalScopes()->lockForUpdate()->find($subjectId);
    }

    /**
     * Setujui step berjalan; step terakhir menyelesaikan request dan
     * (untuk subjek lampiran) memanggil markApproved pemilik subjek.
     *
     * @throws DomainException APPROVAL_ALREADY_DECIDED bila request sudah diputus; SELF_APPROVAL_FORBIDDEN bila aktor adalah maker (langsung atau lewat delegasi atas nama maker)
     * @throws AuthorizationException Bila aktor di luar scope request atau tanpa peran/delegasi untuk step berjalan
     */
    public function approve(int $requestId, int $actorId, ?string $note = null): ApprovalStep
    {
        return DB::transaction(function () use ($requestId, $actorId, $note): ApprovalStep {
            $request = $this->lockPendingRequest($requestId);
            $step = $this->lockCurrentStep($request);
            $delegation = $this->authorizeActor($request, $step, $actorId);

            $isLastStep = $this->pendingStepCount($request) === 1;
            $normalizedNote = $note !== null && trim($note) !== '' ? trim($note) : null;

            $step->status = ApprovalStep::STATUS_APPROVED;
            $step->acted_by = $actorId;
            $step->acted_at = now();
            $step->note = $normalizedNote;
            $step->on_behalf_of = $delegation !== null ? (int) $delegation->delegator_id : null;
            $step->suppressNextAuditLog();
            $step->save();

            $this->writeAudit(
                $request,
                ApprovalStep::class,
                (int) $step->id,
                'approved',
                ['status' => ApprovalStep::STATUS_PENDING],
                $this->stepAuditAfter($step),
                $actorId,
            );

            if ($isLastStep) {
                $request->status = ApprovalRequest::STATUS_APPROVED;
                $request->suppressNextAuditLog();
                $request->save();

                $this->writeAudit(
                    $request,
                    ApprovalRequest::class,
                    (int) $request->id,
                    'approved',
                    ['status' => ApprovalRequest::STATUS_PENDING],
                    ['status' => ApprovalRequest::STATUS_APPROVED],
                    $actorId,
                    $this->stepAuditContext($step),
                );

                $this->applySubjectApproval($request, $actorId);
            }

            return $step;
        });
    }

    /**
     * Tolak step berjalan dan hentikan rantai: request langsung
     * Rejected pada penolakan step mana pun; (untuk subjek lampiran)
     * memanggil reject pemilik subjek.
     *
     * @throws DomainException APPROVAL_ALREADY_DECIDED bila request sudah diputus; SELF_APPROVAL_FORBIDDEN bila aktor adalah maker (langsung atau lewat delegasi atas nama maker)
     * @throws AuthorizationException Bila aktor di luar scope request atau tanpa peran/delegasi untuk step berjalan
     * @throws ValidationException Bila alasan kosong
     */
    public function reject(int $requestId, int $actorId, string $reason): ApprovalStep
    {
        return DB::transaction(function () use ($requestId, $actorId, $reason): ApprovalStep {
            $request = $this->lockPendingRequest($requestId);
            $step = $this->lockCurrentStep($request);
            $delegation = $this->authorizeActor($request, $step, $actorId);

            if (trim($reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => ['Alasan penolakan wajib diisi.'],
                ]);
            }

            $trimmedReason = trim($reason);

            $step->status = ApprovalStep::STATUS_REJECTED;
            $step->acted_by = $actorId;
            $step->acted_at = now();
            $step->note = $trimmedReason;
            $step->on_behalf_of = $delegation !== null ? (int) $delegation->delegator_id : null;
            $step->suppressNextAuditLog();
            $step->save();

            $this->writeAudit(
                $request,
                ApprovalStep::class,
                (int) $step->id,
                'rejected',
                ['status' => ApprovalStep::STATUS_PENDING],
                $this->stepAuditAfter($step),
                $actorId,
            );

            $request->status = ApprovalRequest::STATUS_REJECTED;
            $request->suppressNextAuditLog();
            $request->save();

            $this->writeAudit(
                $request,
                ApprovalRequest::class,
                (int) $request->id,
                'rejected',
                ['status' => ApprovalRequest::STATUS_PENDING],
                ['status' => ApprovalRequest::STATUS_REJECTED],
                $actorId,
                ['reason' => $trimmedReason, ...$this->stepAuditContext($step)],
            );

            $this->applySubjectRejection($request, $actorId, $trimmedReason);

            return $step;
        });
    }

    /**
     * Step Pending berjalan pada request yang masih Pending;
     * request yang sudah diputus tidak memiliki step berjalan.
     */
    public function currentStep(int $approvalRequestId): ?ApprovalStep
    {
        /** @var ApprovalRequest|null $request */
        $request = ApprovalRequest::query()->find($approvalRequestId);

        if ($request === null || $request->status !== ApprovalRequest::STATUS_PENDING) {
            return null;
        }

        /** @var ApprovalStep|null */
        return ApprovalStep::query()
            ->where('approval_request_id', $approvalRequestId)
            ->where('status', ApprovalStep::STATUS_PENDING)
            ->orderBy('step_order')
            ->first();
    }

    public function isApproved(int $requestId): bool
    {
        /** @var ApprovalRequest|null $request */
        $request = ApprovalRequest::query()->find($requestId);

        return $request !== null && $request->status === ApprovalRequest::STATUS_APPROVED;
    }

    /**
     * @throws DomainException APPROVAL_ALREADY_DECIDED bila status bukan Pending
     */
    private function lockPendingRequest(int $requestId): ApprovalRequest
    {
        /** @var ApprovalRequest $request */
        $request = ApprovalRequest::query()->lockForUpdate()->findOrFail($requestId);

        if ($request->status !== ApprovalRequest::STATUS_PENDING) {
            throw new DomainException('APPROVAL_ALREADY_DECIDED');
        }

        return $request;
    }

    /**
     * @throws DomainException APPROVAL_ALREADY_DECIDED bila tidak ada step Pending (data tidak konsisten)
     */
    private function lockCurrentStep(ApprovalRequest $request): ApprovalStep
    {
        /** @var ApprovalStep|null $step */
        $step = ApprovalStep::query()
            ->where('approval_request_id', (int) $request->id)
            ->where('status', ApprovalStep::STATUS_PENDING)
            ->orderBy('step_order')
            ->lockForUpdate()
            ->first();

        if ($step === null) {
            throw new DomainException('APPROVAL_ALREADY_DECIDED');
        }

        return $step;
    }

    private function pendingStepCount(ApprovalRequest $request): int
    {
        return ApprovalStep::query()
            ->where('approval_request_id', (int) $request->id)
            ->where('status', ApprovalStep::STATUS_PENDING)
            ->count();
    }

    /**
     * Urutan (2) self-approval, (3) scope aktor, (4) peran/delegasi.
     * Mengembalikan delegasi bila aktor bertindak lewat delegasi.
     *
     * @throws DomainException SELF_APPROVAL_FORBIDDEN
     * @throws AuthorizationException
     */
    private function authorizeActor(ApprovalRequest $request, ApprovalStep $step, int $actorId): ?ApprovalDelegation
    {
        if ((int) $request->submitted_by === $actorId) {
            throw new DomainException('SELF_APPROVAL_FORBIDDEN');
        }

        $actor = $this->findActor($actorId);

        if (! $this->withinScope($actor, $request)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch request.');
        }

        if ($actor->hasRole($step->role_name)) {
            return null;
        }

        $delegation = $this->delegationService->authorityFor($actorId, $step->role_name, (int) $request->company_id);

        if ($delegation === null) {
            throw new AuthorizationException('Aktor tidak memiliki peran step berjalan maupun delegasi yang aktif.');
        }

        if ((int) $delegation->delegator_id === (int) $request->submitted_by) {
            throw new DomainException('SELF_APPROVAL_FORBIDDEN');
        }

        return $delegation;
    }

    /**
     * Ambil aktor tanpa BranchScope: konteks pemanggil tidak boleh
     * menyembunyikan aktor yang sah dari company yang sama
     * (mis. Direksi branch null saat konteks membawa cabang).
     */
    private function findActor(int $actorId): User
    {
        /** @var User */
        return User::query()
            ->withoutGlobalScope(BranchScope::class)
            ->findOrFail($actorId);
    }

    /**
     * Resolusi scope subjek non-attachment (ruling C-01): hanya untuk
     * subjek model Eloquent, memakai find() (bukan findOrFail) tanpa
     * global scope; company_id/branch_id record dipakai bila atribut
     * ADA dan non-null (isset pada Model), selain itu fallback ke
     * company/branch aktor dari konteks seperti perilaku existing.
     *
     * @return array{?int, ?int}
     */
    private function resolveNonAttachmentScope(string $subjectType, int $subjectId, int $actorId): array
    {
        $actor = $this->findActor($actorId);
        $companyId = $actor->company_id !== null ? (int) $actor->company_id : null;
        $branchId = $actor->branch_id !== null ? (int) $actor->branch_id : null;

        if (is_subclass_of($subjectType, Model::class)) {
            /** @var Model|null $subject */
            $subject = $subjectType::query()->withoutGlobalScopes()->find($subjectId);

            if ($subject !== null) {
                if (isset($subject->company_id)) {
                    $companyId = (int) $subject->company_id;
                }

                if (isset($subject->branch_id)) {
                    $branchId = (int) $subject->branch_id;
                }
            }
        }

        return [$companyId, $branchId];
    }

    private function applySubjectApproval(ApprovalRequest $request, int $actorId): void
    {
        $handler = $this->subjectHandlerRegistry->handlerFor($request->subject_type);

        if ($handler !== null) {
            $this->companyContext->runWith(
                (int) $request->company_id,
                $request->branch_id !== null ? (int) $request->branch_id : null,
                $actorId,
                function () use ($handler, $request, $actorId): void {
                    $handler->onApproved($request, $actorId);
                },
            );

            return;
        }

        if ($request->subject_type === DocumentAttachment::class) {
            // Paket E: DocumentAttachmentService memeriksa ulang aktor
            // CompanyContext di titik service. Bungkus panggilan final
            // dengan runWith(scope request, aktor yang sudah
            // diotorisasi strict di authorizeActor()) agar jalur sah
            // ini tidak patah bila pemanggil ApprovalService tidak
            // membawa CompanyContext; runWith memulihkan konteks lama.
            $this->companyContext->runWith(
                (int) $request->company_id,
                $request->branch_id !== null ? (int) $request->branch_id : null,
                $actorId,
                fn (): DocumentAttachment => $this->attachmentService->markApproved((int) $request->subject_id, $actorId),
            );
        }
    }

    private function applySubjectRejection(ApprovalRequest $request, int $actorId, string $reason): void
    {
        $handler = $this->subjectHandlerRegistry->handlerFor($request->subject_type);

        if ($handler !== null) {
            $this->companyContext->runWith(
                (int) $request->company_id,
                $request->branch_id !== null ? (int) $request->branch_id : null,
                $actorId,
                function () use ($handler, $request, $actorId, $reason): void {
                    $handler->onRejected($request, $actorId, $reason);
                },
            );

            return;
        }

        if ($request->subject_type === DocumentAttachment::class) {
            $this->companyContext->runWith(
                (int) $request->company_id,
                $request->branch_id !== null ? (int) $request->branch_id : null,
                $actorId,
                fn (): DocumentAttachment => $this->attachmentService->reject((int) $request->subject_id, $actorId, $reason),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function stepAuditAfter(ApprovalStep $step): array
    {
        return [
            'status' => $step->status,
            'acted_by' => $step->acted_by !== null ? (int) $step->acted_by : null,
            'acted_at' => $step->acted_at !== null ? $step->acted_at->format('Y-m-d H:i:s') : null,
            'note' => $step->note,
            'on_behalf_of' => $step->on_behalf_of !== null ? (int) $step->on_behalf_of : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stepAuditContext(ApprovalStep $step): array
    {
        return [
            'step_id' => (int) $step->id,
            'step_order' => (int) $step->step_order,
            'role_name' => $step->role_name,
            'on_behalf_of' => $step->on_behalf_of !== null ? (int) $step->on_behalf_of : null,
        ];
    }

    /**
     * Satu baris audit domain yang ter-scope company/branch request
     * (bukan konteks pemanggil) dengan aktor eksplisit — pola
     * runWith Task 7 untuk pemakai AuditLogger manual (pointer T4).
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>|null  $context
     */
    private function writeAudit(ApprovalRequest $request, string $subjectType, int $subjectId, string $event, ?array $before, ?array $after, int $actorId, ?array $context = null): void
    {
        $this->companyContext->runWith(
            (int) $request->company_id,
            $request->branch_id !== null ? (int) $request->branch_id : null,
            $actorId,
            function () use ($subjectType, $subjectId, $event, $before, $after, $actorId, $context): void {
                $this->auditLogger->log(
                    $event,
                    $subjectType,
                    $subjectId,
                    $before,
                    $after,
                    $actorId,
                    $context,
                );
            },
        );
    }
}
