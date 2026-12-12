<?php

namespace App\Domains\Contract\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat VO (adendum kontrak) dan pemirror hasil
 * approval revisi salinan terhadap amendment-nya.
 *
 * VO tidak pernah mengedit revisi Approved lama: createFromVariation
 * menyalin revisi sumber Approved menjadi revisi Draft baru lewat
 * RabRevisionService::copyDraftFrom, dan amendment menautkan
 * keduanya. Pengajuan approval selalu lewat RabRevisionService::
 * submitForApproval pada revisi salinan (chain `rab_revision`,
 * satu pengajuan per VO) — tidak ada chain approval amendment
 * terpisah. Hasil final approval (RabRevisionApprovalHandler)
 * dimirror ke amendment: Approved dengan change_amount dihitung
 * ulang saat itu dari delta total revisi hasil vs revisi sumber,
 * atau Rejected. Snapshot kurva-S revisi lama tidak disentuh oleh
 * approval VO; kurva revisi baru hanya lahir bila di-generate
 * terpisah mengikuti gate Task 10 (tidak ada auto-generate di sini).
 *
 * Urutan createFromVariation mengikuti ruling P-12: seluruh
 * validasi (kontrak/revisi sumber ada, aktor strict-scope kontrak
 * dan revisi sumber, proyek sumber = proyek kontrak, sumber
 * Approved, isi wajib) selesai SEBELUM nomor amendment
 * dialokasikan lewat DocumentNumberService, dan alokasi nomor
 * berjalan sebelum transaksi amendment+salinan dibuka (nomor
 * hangus boleh terjadi bila pembuatan sesudah alokasi gagal;
 * nomor tidak pernah dipakai ulang). Mutasi memeriksa withinScope
 * strict aktor; permission adalah gerbang policy/resource (pola
 * ContractService).
 */
class ContractAmendmentService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly RabRevisionService $rabRevisionService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Buat amendment Draft (`change_amount = '0.00'` sementara) dan
     * revisi salinan Draft dari revisi sumber Approved dalam satu
     * transaksi, lalu tautkan salinan ke amendment.
     *
     * @param  array<string, mixed>  $data  title (opsional; kosong = judul revisi sumber), reason, effective_date (nullable Y-m-d)
     *
     * @throws AuthorizationException Bila aktor di luar scope strict kontrak atau revisi sumber
     * @throws DomainException CONTRACT_AMENDMENT_SOURCE_OUT_OF_SCOPE | RAB_REVISION_NOT_APPROVED
     * @throws ValidationException Bila reason kosong atau effective_date tidak valid
     */
    public function createFromVariation(int $contractId, int $sourceRevisionId, array $data, User $actor): ContractAmendment
    {
        $contract = $this->findContract($contractId);
        $source = $this->findRevision($sourceRevisionId);
        $this->assertWithinStrictScope($actor, $contract);
        $this->assertWithinStrictScope($actor, $source);

        if ((int) $source->project_id !== (int) $contract->project_id) {
            throw new DomainException('CONTRACT_AMENDMENT_SOURCE_OUT_OF_SCOPE');
        }

        if ($source->status !== RabRevision::STATUS_APPROVED) {
            throw new DomainException('RAB_REVISION_NOT_APPROVED');
        }

        $title = trim((string) ($data['title'] ?? ''));
        $title = $title === '' ? (string) $source->title : $title;
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['Alasan VO wajib diisi.'],
            ]);
        }

        $effectiveDate = $this->normalizeOptionalDate($data['effective_date'] ?? null);

        $companyId = (int) $contract->company_id;
        $branchId = $contract->branch_id !== null ? (int) $contract->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Proyek Closed read-only (Paket D): ditolak sebelum
        // nomor amendment dialokasikan; salinan revisi lewat
        // copyDraftFrom juga digerbang yang sama di RabRevisionService.
        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail((int) $contract->project_id);
        $this->assertProjectNotClosed($project);
        $projectCode = (string) $project->getAttribute('code');

        // Nomor dialokasikan SEBELUM transaksi pembuatan dibuka (P-12).
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                $projectCode,
                'amendment',
            ),
        );

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            function () use ($contract, $sourceRevisionId, $title, $reason, $effectiveDate, $number, $companyId, $branchId, $actor): ContractAmendment {
                return DB::transaction(function () use ($contract, $sourceRevisionId, $title, $reason, $effectiveDate, $number, $companyId, $branchId, $actor): ContractAmendment {
                    $amendment = ContractAmendment::create([
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'contract_id' => (int) $contract->id,
                        'source_rab_revision_id' => $sourceRevisionId,
                        'rab_revision_id' => null,
                        'number' => $number,
                        'title' => $title,
                        'reason' => $reason,
                        'effective_date' => $effectiveDate,
                        'change_amount' => '0.00',
                        'status' => ContractAmendment::STATUS_DRAFT,
                    ]);

                    $copy = $this->rabRevisionService->copyDraftFrom($sourceRevisionId, $actor, $title);

                    // Penautan salinan adalah bagian pembuatan yang
                    // sama: observer generik ditekan agar pembuatan
                    // tetap tepat satu baris audit `created`.
                    $amendment->suppressNextAuditLog();
                    $amendment->rab_revision_id = (int) $copy->id;
                    $amendment->save();

                    return $amendment->fresh() ?? $amendment;
                });
            },
        );
    }

    /**
     * Ajukan VO untuk approval: DITERUSKAN ke RabRevisionService::
     * submitForApproval pada revisi salinan (chain `rab_revision`).
     * Pengajuan ulang revisi salinan yang Rejected dari VO yang sama
     * melewati jalur yang sama ini; tidak ada jalur pintas yang
     * melewati service revisi (ruling C-04).
     *
     * @throws AuthorizationException Bila aktor di luar scope strict amendment
     * @throws DomainException CONTRACT_AMENDMENT_NO_RESULT_REVISION Bila amendment belum tertaut revisi hasil
     */
    public function submitForApproval(int $amendmentId, User $actor): ApprovalRequest
    {
        $amendment = $this->findAmendment($amendmentId);
        $this->assertWithinStrictScope($actor, $amendment);

        if ($amendment->rab_revision_id === null) {
            throw new DomainException('CONTRACT_AMENDMENT_NO_RESULT_REVISION');
        }

        return $this->rabRevisionService->submitForApproval((int) $amendment->rab_revision_id, $actor);
    }

    /**
     * Mirror hasil final approval revisi salinan ke amendment yang
     * tertaut padanya (dipanggil RabRevisionApprovalHandler sesudah
     * finalisasi revisi sukses; lazy via app(...) di handler).
     *
     * Approved: amendment menjadi Approved dan `change_amount`
     * dihitung ulang saat itu juga — bcsub(total revisi hasil, total
     * revisi sumber, 2) — sehingga edit item salinan sebelum approve
     * tercermin persis. Rejected: amendment menjadi Rejected
     * (change_amount tidak berubah). Mirror bersifat idempotent
     * terhadap baris amendment yang sama: amendment yang sudah
     * Approved adalah final dan tidak diubah oleh mirror mana pun;
     * penolakan kedua atas amendment yang sudah Rejected tidak
     * menulis apa pun. Resubmit revisi VO yang Rejected lalu
     * Approved karena itu memperbarui baris amendment yang sama ke
     * Approved (ruling C-04), bukan amendment baru kedua. Revisi
     * tanpa amendment terkait: no-op.
     *
     * Setiap transisi amendment menulis tepat satu baris audit
     * manual (`approved`/`rejected`) dengan observer generik
     * ditekan, ter-scope runWith amendment dan aktor approval.
     */
    public function mirrorRevisionOutcome(int $rabRevisionId, bool $approved, int $actorId): void
    {
        $amendment = ContractAmendment::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('rab_revision_id', $rabRevisionId)
            ->first();

        if ($amendment === null) {
            return;
        }

        $this->companyContext->runWith(
            (int) $amendment->company_id,
            $amendment->branch_id !== null ? (int) $amendment->branch_id : null,
            $actorId,
            function () use ($rabRevisionId, $approved, $actorId): void {
                DB::transaction(function () use ($rabRevisionId, $approved, $actorId): void {
                    /** @var ContractAmendment $locked */
                    $locked = ContractAmendment::query()
                        ->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->where('rab_revision_id', $rabRevisionId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($locked->status === ContractAmendment::STATUS_APPROVED) {
                        return;
                    }

                    $beforeStatus = (string) $locked->status;
                    $beforeChangeAmount = bcadd((string) $locked->change_amount, '0', 2);

                    if ($approved) {
                        $resultRevision = $this->findRevision($rabRevisionId);
                        $sourceRevision = $this->findRevision((int) $locked->source_rab_revision_id);
                        $changeAmount = bcsub($resultRevision->totalAmount(), $sourceRevision->totalAmount(), 2);

                        $locked->status = ContractAmendment::STATUS_APPROVED;
                        $locked->change_amount = $changeAmount;
                        $locked->suppressNextAuditLog();
                        $locked->save();

                        $this->writeAudit($locked, 'approved', [
                            'status' => $beforeStatus,
                            'change_amount' => $beforeChangeAmount,
                        ], [
                            'status' => ContractAmendment::STATUS_APPROVED,
                            'change_amount' => $changeAmount,
                        ], $actorId, [
                            'rab_revision_id' => $rabRevisionId,
                            'source_rab_revision_id' => (int) $locked->source_rab_revision_id,
                        ]);

                        return;
                    }

                    if ($beforeStatus === ContractAmendment::STATUS_REJECTED) {
                        return;
                    }

                    $locked->status = ContractAmendment::STATUS_REJECTED;
                    $locked->suppressNextAuditLog();
                    $locked->save();

                    $this->writeAudit($locked, 'rejected', [
                        'status' => $beforeStatus,
                        'change_amount' => $beforeChangeAmount,
                    ], [
                        'status' => ContractAmendment::STATUS_REJECTED,
                        'change_amount' => $beforeChangeAmount,
                    ], $actorId, [
                        'rab_revision_id' => $rabRevisionId,
                        'source_rab_revision_id' => (int) $locked->source_rab_revision_id,
                    ]);
                });
            },
        );
    }

    private function findContract(int $contractId): Contract
    {
        return Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($contractId);
    }

    private function findRevision(int $revisionId): RabRevision
    {
        return RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($revisionId);
    }

    private function findAmendment(int $amendmentId): ContractAmendment
    {
        return ContractAmendment::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($amendmentId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch amendment.');
        }
    }

    private function normalizeOptionalDate(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $date = trim((string) $value);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([
                'effective_date' => ['Tanggal efektif VO tidak valid.'],
            ]);
        }

        return $date;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>|null  $context
     */
    private function writeAudit(ContractAmendment $amendment, string $event, array $before, array $after, int $actorId, ?array $context = null): void
    {
        $this->companyContext->runWith(
            (int) $amendment->company_id,
            $amendment->branch_id !== null ? (int) $amendment->branch_id : null,
            $actorId,
            function () use ($amendment, $event, $before, $after, $actorId, $context): void {
                $this->auditLogger->log(
                    $event,
                    ContractAmendment::class,
                    (int) $amendment->getKey(),
                    $before,
                    $after,
                    $actorId,
                    $context,
                );
            },
        );
    }
}
