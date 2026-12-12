<?php

namespace App\Domains\Contract\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah kontrak, transisi status kontrak,
 * dan penambah jaminan kontrak.
 *
 * Kontrak adalah induk finansial proyek: `branch_id`/`company_id`
 * kontrak selalu diturunkan dari proyek (bukan dari form/data),
 * `currency_code` wajib sama dengan mata uang proyek, dan `number`
 * tidak dapat diisi/diubah dari form/data. Kontrak tidak memiliki
 * approval chain sendiri; VO memakai chain rab_revision (Task 12).
 *
 * Proyek Closed read-only (fix wave final Paket D): create dan
 * addGuarantee memanggil AssertsProjectNotClosed terhadap proyek
 * pemilik kontrak sebelum tulis — pada create sebelum nomor
 * dialokasikan. Method lain service ini di luar daftar Paket D
 * tidak diubah.
 *
 * Urutan create mengikuti ruling P-12: seluruh validasi field wajib
 * dan validasi domain selesai SEBELUM nomor dialokasikan lewat
 * DocumentNumberService, dan alokasi itu berjalan sebelum
 * DB::transaction pembuatan kontrak+jaminan dibuka (nomor hangus
 * boleh terjadi bila pembuatan sesudah alokasi gagal; nomor tidak
 * pernah dipakai ulang). Semua method putus memeriksa withinScope
 * strict aktor terhadap proyek (create) atau kontrak (mutasi).
 * Permission adalah gerbang policy/resource (pola ProjectService).
 */
class ContractService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly DocumentNumberService $documentNumberService,
    ) {}

    /**
     * Buat kontrak Draft untuk proyek, termasuk jaminan awal pada
     * kunci `guarantees` (list<array>) bila diberikan.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek/data company
     * @throws DomainException PROJECT_ALREADY_HAS_CONTRACT | CONTRACT_CURRENCY_MISMATCH | RETENTION_SCHEDULE_EXCEEDS_RETENTION
     * @throws ValidationException Bila field wajib/nilai domain tidak valid
     */
    public function create(array $data, User $actor): Contract
    {
        $project = $this->resolveProjectForCreate($data, $actor);
        $this->assertProjectNotClosed($project);
        $this->assertProjectHasNoContract($project);

        $currencyCode = $this->resolveCurrency($data['currency_code'] ?? null, (string) $project->currency_code);
        $value = $this->requirePositiveMoney($data['value'] ?? null, 'value', 'Nilai kontrak wajib lebih besar dari 0.');
        $retentionPercent = $this->resolveRetentionPercent(
            array_key_exists('retention_percent', $data) ? $data['retention_percent'] : '0.00',
        );
        $schedule = $this->normalizeSchedule($data['retention_release_schedule'] ?? null);
        $this->assertScheduleWithinRetention($schedule, $retentionPercent);

        $startDate = $this->normalizeDate($data['start_date'] ?? null);
        $endDate = $this->normalizeDate($data['end_date'] ?? null);
        $this->assertValidDateRange($startDate, $endDate);

        $guarantees = $this->normalizeGuaranteesInput($data['guarantees'] ?? [], $currencyCode);

        $companyId = (int) $project->company_id;
        $branchId = $project->branch_id !== null ? (int) $project->branch_id : null;
        $actorId = (int) $actor->getAuthIdentifier();

        // Nomor dialokasikan SEBELUM transaksi pembuatan dibuka (P-12).
        $number = $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            fn (): string => $this->documentNumberService->next(
                $companyId,
                $branchId,
                (string) $project->code,
                'contract',
            ),
        );

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'project_id' => (int) $project->id,
            'number' => $number,
            'value' => $value,
            'currency_code' => $currencyCode,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'retention_percent' => $retentionPercent,
            'retention_release_schedule' => $schedule,
            'payment_term_days' => $this->normalizePaymentTermDays($data['payment_term_days'] ?? null),
            'payment_term_description' => $this->normalizeNullableText($data['payment_term_description'] ?? null),
            'status' => Contract::STATUS_DRAFT,
        ];

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            $actorId,
            static function () use ($attributes, $guarantees, $companyId, $branchId): Contract {
                return DB::transaction(static function () use ($attributes, $guarantees, $companyId, $branchId): Contract {
                    $contract = Contract::create($attributes);

                    foreach ($guarantees as $guarantee) {
                        $contract->guarantees()->create([
                            ...$guarantee,
                            'company_id' => $companyId,
                            'branch_id' => $branchId,
                        ]);
                    }

                    return $contract;
                });
            },
        );
    }

    /**
     * Ubah kontrak yang belum Completed/Terminated. `number`,
     * `project_id`, scope, `status`, dan `guarantees` tidak dapat
     * diubah lewat method ini (transisi status hanya lewat
     * activate/complete/terminate; jaminan lewat addGuarantee).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict kontrak
     * @throws DomainException CONTRACT_CLOSED | CONTRACT_CURRENCY_MISMATCH | RETENTION_SCHEDULE_EXCEEDS_RETENTION
     * @throws ValidationException Bila nilai domain tidak valid
     */
    public function update(int $contractId, array $data, User $actor): Contract
    {
        $contract = $this->findContract($contractId);
        $this->assertWithinStrictScope($actor, $contract);

        if ($contract->status === Contract::STATUS_COMPLETED
            || $contract->status === Contract::STATUS_TERMINATED) {
            throw new DomainException('CONTRACT_CLOSED');
        }

        $attributes = $this->resolveUpdateAttributes($contract, $data);

        return $this->companyContext->runWith(
            (int) $contract->company_id,
            $contract->branch_id !== null ? (int) $contract->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static function () use ($contract, $attributes): Contract {
                $contract->update($attributes);

                return $contract;
            },
        );
    }

    /**
     * @throws AuthorizationException Bila aktor di luar scope strict kontrak
     * @throws DomainException CONTRACT_STATUS_INVALID_TRANSITION Bila status bukan Draft
     */
    public function activate(int $contractId, User $actor): Contract
    {
        return $this->transition($contractId, $actor, Contract::STATUS_DRAFT, Contract::STATUS_ACTIVE);
    }

    /**
     * @throws AuthorizationException Bila aktor di luar scope strict kontrak
     * @throws DomainException CONTRACT_STATUS_INVALID_TRANSITION Bila status bukan Active
     */
    public function complete(int $contractId, User $actor): Contract
    {
        return $this->transition($contractId, $actor, Contract::STATUS_ACTIVE, Contract::STATUS_COMPLETED);
    }

    /**
     * @throws AuthorizationException Bila aktor di luar scope strict kontrak
     * @throws DomainException CONTRACT_STATUS_INVALID_TRANSITION Bila status bukan Active
     */
    public function terminate(int $contractId, User $actor): Contract
    {
        return $this->transition($contractId, $actor, Contract::STATUS_ACTIVE, Contract::STATUS_TERMINATED);
    }

    /**
     * Tambah satu jaminan pada kontrak; company/branch diturunkan
     * dari kontrak dan currency_code default mengikuti kontrak.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict kontrak
     * @throws ValidationException Bila field jaminan wajib tidak valid
     */
    public function addGuarantee(int $contractId, array $data, User $actor): ContractGuarantee
    {
        $contract = $this->findContract($contractId);
        $this->assertWithinStrictScope($actor, $contract);
        $this->assertProjectNotClosed($this->findProject((int) $contract->project_id));

        $attributes = [
            ...$this->normalizeGuarantee($data, '', (string) $contract->currency_code),
            'company_id' => (int) $contract->company_id,
            'branch_id' => $contract->branch_id !== null ? (int) $contract->branch_id : null,
            'contract_id' => (int) $contract->id,
        ];

        return $this->companyContext->runWith(
            (int) $contract->company_id,
            $contract->branch_id !== null ? (int) $contract->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static fn (): ContractGuarantee => ContractGuarantee::create($attributes),
        );
    }

    private function transition(int $contractId, User $actor, string $fromStatus, string $toStatus): Contract
    {
        $contract = $this->findContract($contractId);
        $this->assertWithinStrictScope($actor, $contract);

        if ($contract->status !== $fromStatus) {
            throw new DomainException('CONTRACT_STATUS_INVALID_TRANSITION');
        }

        return $this->companyContext->runWith(
            (int) $contract->company_id,
            $contract->branch_id !== null ? (int) $contract->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static function () use ($contract, $toStatus): Contract {
                $contract->update(['status' => $toStatus]);

                return $contract;
            },
        );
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

        if (array_key_exists('company_id', $data)
            && $data['company_id'] !== null
            && $data['company_id'] !== ''
            && (int) $data['company_id'] !== (int) $project->company_id) {
            throw new AuthorizationException('Company data tidak sama dengan company proyek.');
        }

        return $project;
    }

    private function assertProjectHasNoContract(Project $project): void
    {
        // withoutGlobalScopes ikut melihat baris terarsip: unique DB
        // project_id juga permanen, jadi arsip tetap menghalangi.
        $exists = Contract::query()
            ->withoutGlobalScopes()
            ->where('project_id', (int) $project->id)
            ->exists();

        if ($exists) {
            throw new DomainException('PROJECT_ALREADY_HAS_CONTRACT');
        }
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

    private function findContract(int $contractId): Contract
    {
        return Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($contractId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch kontrak.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveUpdateAttributes(Contract $contract, array $data): array
    {
        $attributes = [];

        if (array_key_exists('value', $data)) {
            $attributes['value'] = $this->requirePositiveMoney($data['value'], 'value', 'Nilai kontrak wajib lebih besar dari 0.');
        }

        if (array_key_exists('currency_code', $data)) {
            $expectedCurrency = $contract->project !== null
                ? (string) $contract->project->currency_code
                : (string) $contract->currency_code;
            $attributes['currency_code'] = $this->resolveCurrency($data['currency_code'], $expectedCurrency);
        }

        if (array_key_exists('retention_percent', $data) || array_key_exists('retention_release_schedule', $data)) {
            $effectiveRetention = array_key_exists('retention_percent', $data)
                ? $this->resolveRetentionPercent($data['retention_percent'])
                : (string) $contract->retention_percent;
            $effectiveSchedule = array_key_exists('retention_release_schedule', $data)
                ? $this->normalizeSchedule($data['retention_release_schedule'])
                : $contract->retention_release_schedule;

            $this->assertScheduleWithinRetention($effectiveSchedule, $effectiveRetention);

            if (array_key_exists('retention_percent', $data)) {
                $attributes['retention_percent'] = $effectiveRetention;
            }

            if (array_key_exists('retention_release_schedule', $data)) {
                $attributes['retention_release_schedule'] = $effectiveSchedule;
            }
        }

        if (array_key_exists('start_date', $data) || array_key_exists('end_date', $data)) {
            $startDate = array_key_exists('start_date', $data)
                ? $this->normalizeDate($data['start_date'])
                : $this->normalizeDate($contract->start_date);
            $endDate = array_key_exists('end_date', $data)
                ? $this->normalizeDate($data['end_date'])
                : $this->normalizeDate($contract->end_date);

            $this->assertValidDateRange($startDate, $endDate);

            if (array_key_exists('start_date', $data)) {
                $attributes['start_date'] = $startDate;
            }

            if (array_key_exists('end_date', $data)) {
                $attributes['end_date'] = $endDate;
            }
        }

        if (array_key_exists('payment_term_days', $data)) {
            $attributes['payment_term_days'] = $this->normalizePaymentTermDays($data['payment_term_days']);
        }

        if (array_key_exists('payment_term_description', $data)) {
            $attributes['payment_term_description'] = $this->normalizeNullableText($data['payment_term_description']);
        }

        return $attributes;
    }

    private function resolveCurrency(mixed $value, string $expectedCurrency): string
    {
        $expected = strtoupper(trim($expectedCurrency));

        if ($value === null || trim((string) $value) === '') {
            return $expected;
        }

        $currency = strtoupper(trim((string) $value));

        if ($currency !== $expected) {
            throw new DomainException('CONTRACT_CURRENCY_MISMATCH');
        }

        return $currency;
    }

    private function requirePositiveMoney(mixed $value, string $field, string $message): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        $normalized = $this->decimalString($value);

        if (bccomp($normalized, '0', 2) <= 0) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        return $normalized;
    }

    private function resolveRetentionPercent(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            throw ValidationException::withMessages([
                'retention_percent' => ['Persen retensi wajib diisi.'],
            ]);
        }

        $normalized = $this->decimalString($value);

        if (bccomp($normalized, '0', 2) < 0 || bccomp($normalized, '100', 2) > 0) {
            throw ValidationException::withMessages([
                'retention_percent' => ['Persen retensi harus antara 0 dan 100.'],
            ]);
        }

        return $normalized;
    }

    /**
     * @return list<array{stage: string, percent: string, conditions: list<string>}>|null
     */
    private function normalizeSchedule(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'retention_release_schedule' => ['Jadwal pelepasan retensi tidak valid.'],
            ]);
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Jadwal pelepasan retensi tidak valid.'],
                ]);
            }

            $stage = trim((string) ($item['stage'] ?? ''));

            if ($stage === '') {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Stage pelepasan retensi wajib diisi.'],
                ]);
            }

            $percent = $item['percent'] ?? null;

            if ($percent === null || $percent === '' || ! is_numeric($percent)) {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Persen pelepasan retensi wajib diisi.'],
                ]);
            }

            $normalizedPercent = $this->decimalString($percent);

            if (bccomp($normalizedPercent, '0', 2) < 0) {
                throw ValidationException::withMessages([
                    'retention_release_schedule' => ['Persen pelepasan retensi tidak boleh negatif.'],
                ]);
            }

            $items[] = [
                'stage' => $stage,
                'percent' => $normalizedPercent,
                'conditions' => $this->normalizeConditions($item['conditions'] ?? []),
            ];
        }

        return $items === [] ? null : $items;
    }

    /**
     * @return list<string>
     */
    private function normalizeConditions(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            return trim($value) === '' ? [] : [trim($value)];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'retention_release_schedule' => ['Kondisi pelepasan retensi tidak valid.'],
            ]);
        }

        $conditions = [];

        foreach ($value as $condition) {
            $text = trim((string) $condition);

            if ($text !== '') {
                $conditions[] = $text;
            }
        }

        return $conditions;
    }

    /**
     * @param  list<array{stage: string, percent: string, conditions: list<string>}>|null  $schedule
     */
    private function assertScheduleWithinRetention(?array $schedule, string $retentionPercent): void
    {
        $total = '0.00';

        foreach ($schedule ?? [] as $item) {
            $total = bcadd($total, (string) $item['percent'], 2);
        }

        if (bccomp($total, $retentionPercent, 2) > 0) {
            throw new DomainException('RETENTION_SCHEDULE_EXCEEDS_RETENTION');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeGuaranteesInput(mixed $value, string $defaultCurrency): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                'guarantees' => ['Jaminan awal tidak valid.'],
            ]);
        }

        $guarantees = [];

        foreach (array_values($value) as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages([
                    "guarantees.{$index}" => ['Jaminan awal tidak valid.'],
                ]);
            }

            $guarantees[] = $this->normalizeGuarantee($item, "guarantees.{$index}.", $defaultCurrency);
        }

        return $guarantees;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeGuarantee(array $data, string $keyPrefix, string $defaultCurrency): array
    {
        $type = $data['type'] ?? null;
        $type = $type === null || trim((string) $type) === ''
            ? ContractGuarantee::TYPE_PERFORMANCE
            : trim((string) $type);

        if (! in_array($type, ContractGuarantee::TYPES, true)) {
            throw ValidationException::withMessages([
                $keyPrefix.'type' => ['Jenis jaminan tidak dikenal.'],
            ]);
        }

        $amount = $this->requirePositiveMoney(
            $data['amount'] ?? null,
            $keyPrefix.'amount',
            'Nilai jaminan wajib lebih besar dari 0.',
        );

        $issuer = trim((string) ($data['issuer'] ?? ''));

        if ($issuer === '') {
            throw ValidationException::withMessages([
                $keyPrefix.'issuer' => ['Penerbit jaminan wajib diisi.'],
            ]);
        }

        $issuedDate = $this->normalizeDate($data['issued_date'] ?? null);
        $expiresOn = $this->normalizeOptionalDate($data['expires_on'] ?? null, $keyPrefix.'expires_on');

        $currencyValue = $data['currency_code'] ?? null;
        $currencyCode = $currencyValue === null || trim((string) $currencyValue) === ''
            ? strtoupper(trim($defaultCurrency))
            : strtoupper(trim((string) $currencyValue));

        return [
            'type' => $type,
            'amount' => $amount,
            'currency_code' => $currencyCode,
            'issuer' => $issuer,
            'issued_date' => $issuedDate,
            'expires_on' => $expiresOn,
        ];
    }

    private function normalizeOptionalDate(mixed $value, string $field): string
    {
        $date = $this->normalizeDate($value);

        if ($date === null) {
            throw ValidationException::withMessages([
                $field => ['Tanggal kedaluwarsa jaminan wajib diisi.'],
            ]);
        }

        return $date;
    }

    private function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $date = trim((string) $value);

        return $date === '' ? null : $date;
    }

    private function assertValidDateRange(?string $startDate, ?string $endDate): void
    {
        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            throw ValidationException::withMessages([
                'end_date' => ['Tanggal selesai kontrak harus setelah atau sama dengan tanggal mulai.'],
            ]);
        }
    }

    private function normalizePaymentTermDays(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([
                'payment_term_days' => ['Hari syarat termin tidak boleh negatif.'],
            ]);
        }

        return (int) $value;
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function decimalString(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return bcadd(number_format((float) $value, 2, '.', ''), '0', 2);
        }

        return bcadd(trim((string) $value), '0', 2);
    }
}
