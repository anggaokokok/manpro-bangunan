<?php

namespace App\Domains\FieldHR\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pencatat entri upah manual per periode (Task 8
 * Tahap 6): PayrollEntry adalah rekap KEWAJIBAN kepada worker/
 * subkon — BUKAN transaksi kas dan BUKAN Payable Tahap 4.
 * Service ini tidak memanggil PayableService, tidak menulis
 * `payables`, dan tidak membaca Attendance untuk menghitung
 * apa pun.
 *
 * `amount` adalah nilai manual per entri apa adanya: master
 * Worker/Subcontractor tidak membawa field tarif, sehingga
 * tidak ada tarif x hari, tidak ada derivasi dari kehadiran,
 * dan tidak ada hitung BPJS/pajak/potongan. Mata uang entri
 * adalah snapshot `Project.currency_code` saat create.
 * Duplikat (orang, periode) diperbolehkan sebagai baris
 * kewajiban terpisah (ruling C-7) — tidak ada pemeriksaan
 * duplikat di service ini.
 *
 * Titik periode: payroll adalah record terposting (tidak ada
 * lifecycle Draft, tidak ada update), jadi
 * `ensureOpen(period_start)` DAN `ensureOpen(period_end)`
 * berjalan sebagai bagian validasi terakhir — fail-closed
 * pada kedua ujung rentang. Nomor `payroll` dialokasikan
 * DocumentNumberService::next dengan protokol P-12: seluruh
 * validasi selesai sebelum alokasi, alokasi di dalam
 * runWith(scope proyek, aktor) SEBELUM transaksi penulis —
 * kegagalan validasi tidak membakar nomor.
 *
 * Pembuatan menghasilkan satu audit generik observer
 * (`created`) di dalam CompanyContext proyek.
 */
class PayrollEntryService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly DocumentNumberService $documentNumberService,
        private readonly PeriodLockService $periodLockService,
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Catat satu kewajiban upah manual untuk satu periode.
     *
     * @param  array<string, mixed>  $data  project_id, period_start, period_end, amount, worker_id?|subcontractor_id?, rab_item_id?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PAYROLL_WORKER_NOT_USABLE | PAYROLL_SUBCONTRACTOR_NOT_USABLE | PAYROLL_RAB_ITEM_NOT_USABLE | PROJECT_CLOSED | PERIOD_CLOSED | PERIOD_NOT_DEFINED
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila periode/source/amount tidak valid
     */
    public function create(array $data, User $actor): PayrollEntry
    {
        $project = $this->findProjectForWrite($data['project_id'] ?? null);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $resolved = $this->resolvePayroll($data, $project);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();
        $periodStartAt = new DateTimeImmutable($resolved['period_start']);
        $periodEndAt = new DateTimeImmutable($resolved['period_end']);

        // ensureOpen pada KEDUA ujung periode adalah bagian
        // validasi: periode Closed mana pun menolak sebelum
        // nomor dialokasikan (fail-closed kedua ujung).
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            $periodStartAt,
        );
        $this->periodLockService->ensureOpen(
            $companyId,
            $branchId,
            (int) $project->id,
            $periodEndAt,
        );

        // P-12: alokasi dalam runWith(scope proyek, aktor) dan
        // SEBELUM transaksi penulis. Kegagalan validasi di atas
        // tidak membakar nomor; nomor teralokasi tidak pernah
        // dipakai ulang walau transaksi penulis rollback.
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'payroll',
                at: $periodStartAt,
            ),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'number' => $number,
            'worker_id' => $resolved['worker_id'],
            'subcontractor_id' => $resolved['subcontractor_id'],
            'rab_item_id' => $resolved['rab_item_id'],
            'period_start' => $resolved['period_start'],
            'period_end' => $resolved['period_end'],
            'amount' => $resolved['amount'],
            'currency_code' => (string) $project->currency_code,
            'notes' => $resolved['notes'],
            'recorded_by' => $actorId,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): PayrollEntry => DB::transaction(
                fn (): PayrollEntry => PayrollEntry::create($attributes),
            ),
        );
    }

    /**
     * Validasi penuh tanpa menulis apa pun: parse periode
     * ketat + rentang -> sumber tepat satu -> usability
     * anti-arsip aktif se-scope proyek (persis pola Task 7)
     * -> RabItem opsional proyek sama -> amount manual.
     * Tidak ada bacaan Attendance, tarif master, atau hari
     * kerja dalam perhitungan apa pun.
     *
     * @param  array<string, mixed>  $data
     * @return array{worker_id: ?int, subcontractor_id: ?int, rab_item_id: ?int, period_start: string, period_end: string, amount: string, notes: ?string}
     *
     * @throws DomainException PAYROLL_WORKER_NOT_USABLE | PAYROLL_SUBCONTRACTOR_NOT_USABLE | PAYROLL_RAB_ITEM_NOT_USABLE
     * @throws ValidationException Bila periode/source/amount tidak valid
     */
    private function resolvePayroll(array $data, Project $project): array
    {
        $periodStart = $this->parseDate($data['period_start'] ?? null, 'period_start');
        $periodEnd = $this->parseDate($data['period_end'] ?? null, 'period_end');

        if ($periodStart > $periodEnd) {
            throw ValidationException::withMessages([
                'period_end' => ['Akhir periode upah tidak boleh mendahului awal periode.'],
            ]);
        }

        $workerValue = $data['worker_id'] ?? null;
        $subcontractorValue = $data['subcontractor_id'] ?? null;
        $hasWorker = $workerValue !== null && $workerValue !== '';
        $hasSubcontractor = $subcontractorValue !== null && $subcontractorValue !== '';

        if ($hasWorker === $hasSubcontractor) {
            throw ValidationException::withMessages([
                'source' => ['Upah wajib terisi tepat satu sumber: worker atau subkontraktor.'],
            ]);
        }

        if ($hasWorker) {
            $workerId = (int) $this->resolveUsableWorker($workerValue, $project)->id;
            $subcontractorId = null;
        } else {
            $workerId = null;
            $subcontractorId = (int) $this->resolveUsableSubcontractor($subcontractorValue, $project)->id;
        }

        return [
            'worker_id' => $workerId,
            'subcontractor_id' => $subcontractorId,
            'rab_item_id' => $this->resolveRabItemId($data['rab_item_id'] ?? null, $project),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'amount' => $this->normalizeAmount($data['amount'] ?? null),
            'notes' => $this->normalizeNullableText($data['notes'] ?? null),
        ];
    }

    /**
     * Worker usable untuk payroll baru: ditemukan tanpa
     * trashed, aktif, se-company dengan proyek, dan branch_id
     * null atau sama dengan branch proyek (pola Task 7).
     *
     * @throws DomainException PAYROLL_WORKER_NOT_USABLE
     */
    private function resolveUsableWorker(mixed $value, Project $project): Worker
    {
        $workerId = $this->positiveId($value);

        if ($workerId === null) {
            throw new DomainException('PAYROLL_WORKER_NOT_USABLE');
        }

        // withoutGlobalScopes ikut melepas SoftDeletingScope,
        // jadi whereNull('deleted_at') eksplisit menolak
        // worker terarsip.
        $worker = Worker::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($workerId);

        if ($worker === null
            || ! $worker->is_active
            || (int) $worker->company_id !== (int) $project->company_id
            || ! $this->branchCompatible($worker->branch_id, $project)) {
            throw new DomainException('PAYROLL_WORKER_NOT_USABLE');
        }

        return $worker;
    }

    /**
     * Subkon usable untuk payroll baru: pemeriksaan sama
     * dengan worker.
     *
     * @throws DomainException PAYROLL_SUBCONTRACTOR_NOT_USABLE
     */
    private function resolveUsableSubcontractor(mixed $value, Project $project): Subcontractor
    {
        $subcontractorId = $this->positiveId($value);

        if ($subcontractorId === null) {
            throw new DomainException('PAYROLL_SUBCONTRACTOR_NOT_USABLE');
        }

        $subcontractor = Subcontractor::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find($subcontractorId);

        if ($subcontractor === null
            || ! $subcontractor->is_active
            || (int) $subcontractor->company_id !== (int) $project->company_id
            || ! $this->branchCompatible($subcontractor->branch_id, $project)) {
            throw new DomainException('PAYROLL_SUBCONTRACTOR_NOT_USABLE');
        }

        return $subcontractor;
    }

    /**
     * Kompatibilitas cabang brief: branch_id entitas master
     * null atau sama dengan branch proyek.
     */
    private function branchCompatible(mixed $entityBranchId, Project $project): bool
    {
        if ($entityBranchId === null) {
            return true;
        }

        $projectBranchId = $project->branch_id !== null ? (int) $project->branch_id : null;

        return (int) $entityBranchId === $projectBranchId;
    }

    /**
     * RabItem opsional: kosong menjadi null; bila terisi wajib
     * item tanpa trashed milik proyek yang sama.
     *
     * @throws DomainException PAYROLL_RAB_ITEM_NOT_USABLE
     */
    private function resolveRabItemId(mixed $value, Project $project): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $itemId = $this->positiveId($value);
        $item = $itemId !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($itemId)
            : null;

        if ($item === null || (int) $item->project_id !== (int) $project->id) {
            throw new DomainException('PAYROLL_RAB_ITEM_NOT_USABLE');
        }

        return (int) $item->id;
    }

    /**
     * Amount upah wajib string yang sesudah trim lolos regex
     * desimal `^\d+(\.\d+)?$` (eksponen, tanda, dan pemisah
     * ribuan ditolak sebelum bcmath), maksimal 2 digit
     * desimal tanpa pembulatan, dinormalisasi bcadd skala 2,
     * dan > 0.
     *
     * @throws ValidationException field amount
     */
    private function normalizeAmount(mixed $value): string
    {
        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'amount' => ['Amount upah wajib berupa teks angka desimal.'],
            ]);
        }

        $trimmed = trim($value);

        if (preg_match('/^\d+(\.\d+)?$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'amount' => ['Amount upah wajib angka desimal tanpa tanda atau eksponen.'],
            ]);
        }

        $decimalPart = str_contains($trimmed, '.')
            ? substr($trimmed, (int) strpos($trimmed, '.') + 1)
            : '';

        if (strlen($decimalPart) > 2) {
            throw ValidationException::withMessages([
                'amount' => ['Amount upah maksimal 2 digit desimal.'],
            ]);
        }

        $normalized = bcadd($trimmed, '0', 2);

        if (bccomp($normalized, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Amount upah wajib lebih dari nol.'],
            ]);
        }

        return $normalized;
    }

    /**
     * Parse ketat Y-m-d pola ScheduleService::parseDate:
     * createFromFormat '!Y-m-d' + round-trip; tanggal kalender
     * tidak nyata (2026-02-30) ditolak, bukan rollover.
     *
     * @throws ValidationException field yang diberikan
     */
    private function parseDate(mixed $value, string $field): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

            if ($parsed !== false && $parsed->format('Y-m-d') === $trimmed) {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => ['Tanggal harus berformat Y-m-d.'],
        ]);
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function findProjectForWrite(mixed $value): Project
    {
        $projectId = $this->positiveId($value);

        if ($projectId === null) {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib dipilih.'],
            ]);
        }

        return $this->findProject($projectId);
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak proyek terarsip (ModelNotFound).
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch payroll.');
        }
    }

    /**
     * Id positif dari nilai mixed (int, float integral, atau
     * string numerik polos); selain itu null. String eksponen
     * ditolak regex pola existing.
     */
    private function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value
            && $value > 0 && $value <= (float) PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $id = (int) trim($value);

            return $id > 0 ? $id : null;
        }

        return null;
    }
}
