<?php

namespace App\Domains\Contract\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Currency\Models\Currency;
use App\Domains\Platform\Currency\Services\CurrencyService;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use DateTimeInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah proyek dan satu-satunya jalur
 * transisi status proyek (activate/close).
 *
 * Semua method memeriksa scope strict aktor terhadap record
 * (withinScope, pola ApprovalService/MaterialService) sebelum
 * mutasi; pelanggaran adalah AuthorizationException. Permission
 * adalah gerbang policy/resource (pola yang sama: service tidak
 * memeriksa permission, sehingga pemanggil langsung diuji
 * perilaku domainnya). Mutasi dibungkus runWith(scope proyek,
 * aktor) mengikuti pola T7/T8 agar aktor dan scope baris audit
 * adalah aktor yang diotorisasi dan scope proyek, termasuk bila
 * pemanggil non-HTTP tanpa konteks.
 *
 * Client wajib se-company dengan proyek; PM wajib se-company dan
 * kompatibel cabang terhadap branch proyek (bila keduanya tidak
 * null, branch wajib sama). Currency wajib ada di tabel currencies
 * atau sama dengan CurrencyService::defaultCurrency() (fallback
 * fondasi 'IDR').
 *
 * Penugasan BARU (ruling arsip): referensi terarsip tidak tersedia
 * untuk proyek baru — client soft-deleted diperlakukan sama seperti
 * client tidak ada/di luar scope (PROJECT_CLIENT_OUT_OF_SCOPE), dan
 * PM wajib is_active=true (PROJECT_MANAGER_OUT_OF_SCOPE bila
 * nonaktif). Pengecualian historis hanya pada update: nilai
 * client/PM yang sama persis dengan nilai tersimpan tetap lolos
 * walau kini terarsip/nonaktif, tanpa mengubah tautan lama.
 */
class ProjectService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    /**
     * @var list<string>
     */
    private const FILLABLE = [
        'company_id',
        'branch_id',
        'code',
        'name',
        'client_id',
        'project_manager_id',
        'estimated_value',
        'currency_code',
        'start_date',
        'end_date',
        'status',
    ];

    /**
     * @var list<string>
     */
    private const STATUSES = [
        Project::STATUS_DRAFT,
        Project::STATUS_ACTIVE,
        Project::STATUS_CLOSED,
    ];

    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly CurrencyService $currencyService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict data proyek
     * @throws DomainException PROJECT_CLIENT_OUT_OF_SCOPE | PROJECT_MANAGER_OUT_OF_SCOPE
     * @throws ValidationException Bila field wajib kosong, currency tak dikenal, atau rentang tanggal terbalik
     */
    public function create(array $data, User $actor): Project
    {
        $companyId = $this->resolveCreateCompanyId($data, $actor);
        $branchId = $this->resolveCreateBranchId($data, $actor);

        $this->assertWithinStrictScope($actor, new Project([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]));

        $attributes = $this->normalizeAttributes($data);
        $attributes['company_id'] = $companyId;
        $attributes['branch_id'] = $branchId;

        $this->assertCreateRequired($attributes, $companyId);

        $this->assertClientInScope((int) $attributes['client_id'], $companyId);
        $this->assertProjectManagerInScope((int) $attributes['project_manager_id'], $companyId, $branchId);

        $attributes['currency_code'] = $this->resolveCurrency($attributes['currency_code'] ?? null);
        $attributes['status'] = $this->resolveCreateStatus($attributes['status'] ?? null);
        $this->assertValidDateRange(
            $attributes['start_date'] ?? null,
            $attributes['end_date'] ?? null,
        );

        return $this->companyContext->runWith(
            $companyId,
            $branchId,
            (int) $actor->getAuthIdentifier(),
            static function () use ($attributes): Project {
                return Project::create($attributes);
            },
        );
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | PROJECT_CLIENT_OUT_OF_SCOPE | PROJECT_MANAGER_OUT_OF_SCOPE | PROJECT_STATUS_INVALID_TRANSITION
     * @throws ValidationException Bila currency tak dikenal atau rentang tanggal efektif terbalik
     */
    public function update(int $projectId, array $data, User $actor): Project
    {
        $project = $this->findProject($projectId);

        $this->assertWithinStrictScope($actor, $project);

        $this->assertProjectNotClosed($project);

        $attributes = $this->normalizeAttributes($data);

        $effectiveCompanyId = $this->resolveEffectiveCompanyId($attributes, $project);
        $effectiveBranchId = $this->resolveEffectiveBranchId($attributes, $project);

        if (array_key_exists('company_id', $attributes) || array_key_exists('branch_id', $attributes)) {
            $this->assertWithinStrictScope($actor, new Project([
                'company_id' => $effectiveCompanyId,
                'branch_id' => $effectiveBranchId,
            ]));
        }

        if (array_key_exists('client_id', $attributes) || array_key_exists('company_id', $attributes)) {
            $candidateClientId = (int) ($attributes['client_id'] ?? $project->client_id);

            // Nilai sama dengan tersimpan = tautan historis: client
            // yang kini terarsip tetap lolos (penugasan bukan baru);
            // nilai berbeda wajib client aktif se-company.
            $this->assertClientInScope(
                $candidateClientId,
                $effectiveCompanyId,
                $candidateClientId === (int) $project->client_id,
            );
        }

        if (array_key_exists('project_manager_id', $attributes)
            || array_key_exists('company_id', $attributes)
            || array_key_exists('branch_id', $attributes)) {
            $candidateProjectManagerId = (int) ($attributes['project_manager_id'] ?? $project->project_manager_id);

            // Sama seperti client: PM sama dengan tersimpan tetap
            // lolos walau kini nonaktif; PM baru wajib aktif.
            $this->assertProjectManagerInScope(
                $candidateProjectManagerId,
                $effectiveCompanyId,
                $effectiveBranchId,
                $candidateProjectManagerId === (int) $project->project_manager_id,
            );
        }

        $attributes = $this->resolveUpdateAttributes($attributes, $project);

        return $this->companyContext->runWith(
            $effectiveCompanyId,
            $effectiveBranchId,
            (int) $actor->getAuthIdentifier(),
            static function () use ($project, $attributes): Project {
                $project->update($attributes);

                return $project;
            },
        );
    }

    /**
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_STATUS_INVALID_TRANSITION Bila status bukan Draft
     */
    public function activate(int $projectId, User $actor): Project
    {
        $project = $this->findProject($projectId);

        $this->assertWithinStrictScope($actor, $project);

        if ($project->status !== Project::STATUS_DRAFT) {
            throw new DomainException('PROJECT_STATUS_INVALID_TRANSITION');
        }

        return $this->transition($project, Project::STATUS_ACTIVE, $actor);
    }

    /**
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_STATUS_INVALID_TRANSITION Bila status bukan Draft/Active
     */
    public function close(int $projectId, User $actor): Project
    {
        $project = $this->findProject($projectId);

        $this->assertWithinStrictScope($actor, $project);

        if ($project->status !== Project::STATUS_DRAFT && $project->status !== Project::STATUS_ACTIVE) {
            throw new DomainException('PROJECT_STATUS_INVALID_TRANSITION');
        }

        return $this->transition($project, Project::STATUS_CLOSED, $actor);
    }

    private function transition(Project $project, string $status, User $actor): Project
    {
        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static function () use ($project, $status): Project {
                $project->update(['status' => $status]);

                return $project;
            },
        );
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient: keputusan scope
        // diambil withinScope terhadap aktor eksplisit di sini. Baris
        // terarsip (soft-deleted) tidak dapat diubah lewat service.
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek.');
        }
    }

    /**
     * Validasi penugasan client. Penugasan baru mengecualikan
     * client terarsip (soft-deleted) — diperlakukan sama seperti tidak
     * ada/di luar scope dengan exception yang sama. Satu-satunya
     * pengecualian: $allowTrashed=true pada update historis bila
     * nilai client sama persis dengan nilai tersimpan.
     */
    private function assertClientInScope(int $clientId, int $companyId, bool $allowTrashed = false): void
    {
        $query = Client::query()->withoutGlobalScopes();

        if (! $allowTrashed) {
            $query->whereNull('deleted_at');
        }

        $client = $query->find($clientId);

        if ($client === null || (int) $client->company_id !== $companyId) {
            throw new DomainException('PROJECT_CLIENT_OUT_OF_SCOPE');
        }
    }

    /**
     * Validasi penugasan PM. Lookup tanpa global scope tetap dipakai
     * untuk penentuan scope eksplisit (company/kompatibilitas
     * cabang); penugasan baru juga wajib is_active=true.
     * $allowInactive=true hanya untuk update historis bila PM sama
     * persis dengan PM tersimpan.
     */
    private function assertProjectManagerInScope(
        int $projectManagerId,
        int $companyId,
        ?int $branchId,
        bool $allowInactive = false,
    ): void {
        $projectManager = User::query()->withoutGlobalScopes()->find($projectManagerId);

        if ($projectManager === null
            || (int) $projectManager->company_id !== $companyId
            || (! $allowInactive && ! (bool) $projectManager->is_active)) {
            throw new DomainException('PROJECT_MANAGER_OUT_OF_SCOPE');
        }

        if ($branchId !== null
            && $projectManager->branch_id !== null
            && (int) $projectManager->branch_id !== $branchId) {
            throw new DomainException('PROJECT_MANAGER_OUT_OF_SCOPE');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $data
     */
    private function resolveUpdateAttributes(array $attributes, Project $project): array
    {
        if (array_key_exists('currency_code', $attributes)) {
            $attributes['currency_code'] = $this->resolveCurrency($attributes['currency_code']);
        }

        if (array_key_exists('start_date', $attributes) || array_key_exists('end_date', $attributes)) {
            $this->assertValidDateRange(
                $attributes['start_date'] ?? $this->dateString($project->start_date),
                $attributes['end_date'] ?? $this->dateString($project->end_date),
            );
        }

        if (array_key_exists('status', $attributes)) {
            $attributes['status'] = $this->resolveUpdateStatus(
                (string) $attributes['status'],
                (string) $project->status,
            );
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCreateCompanyId(array $data, User $actor): ?int
    {
        if (array_key_exists('company_id', $data) && $data['company_id'] !== null && $data['company_id'] !== '') {
            return (int) $data['company_id'];
        }

        return $actor->company_id !== null ? (int) $actor->company_id : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCreateBranchId(array $data, User $actor): ?int
    {
        if (array_key_exists('branch_id', $data)) {
            return $data['branch_id'] !== null && $data['branch_id'] !== ''
                ? (int) $data['branch_id']
                : null;
        }

        return $actor->branch_id !== null ? (int) $actor->branch_id : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function resolveEffectiveCompanyId(array $attributes, Project $project): int
    {
        if (array_key_exists('company_id', $attributes)) {
            if ($attributes['company_id'] === null || $attributes['company_id'] === '') {
                throw ValidationException::withMessages([
                    'company_id' => ['Company proyek wajib diisi.'],
                ]);
            }

            return (int) $attributes['company_id'];
        }

        return (int) $project->company_id;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function resolveEffectiveBranchId(array $attributes, Project $project): ?int
    {
        if (array_key_exists('branch_id', $attributes)) {
            return $attributes['branch_id'] !== null && $attributes['branch_id'] !== ''
                ? (int) $attributes['branch_id']
                : null;
        }

        return $project->branch_id !== null ? (int) $project->branch_id : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertCreateRequired(array $attributes, ?int $companyId): void
    {
        $errors = [];

        if ($companyId === null) {
            $errors['company_id'] = ['Company proyek wajib diisi.'];
        }

        foreach (['code', 'name', 'client_id', 'project_manager_id'] as $field) {
            if (! array_key_exists($field, $attributes) || $attributes[$field] === null || $attributes[$field] === '') {
                $errors[$field] = ["{$field} wajib diisi."];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function resolveCurrency(mixed $value): string
    {
        $currency = strtoupper(trim((string) ($value ?? '')));

        if ($currency === '') {
            $currency = $this->currencyService->defaultCurrency();
        }

        $defaultCurrency = $this->currencyService->defaultCurrency();

        if ($currency !== $defaultCurrency
            && ! Currency::query()->where('code', $currency)->exists()) {
            throw ValidationException::withMessages([
                'currency_code' => ['Mata uang tidak dikenal.'],
            ]);
        }

        return $currency;
    }

    private function resolveCreateStatus(mixed $value): string
    {
        $status = $value !== null && $value !== '' ? (string) $value : Project::STATUS_DRAFT;

        if (! in_array($status, self::STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Status proyek tidak dikenal.'],
            ]);
        }

        return $status;
    }

    private function resolveUpdateStatus(string $status, string $currentStatus): string
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Status proyek tidak dikenal.'],
            ]);
        }

        if ($status === $currentStatus) {
            return $status;
        }

        $allowed = ($currentStatus === Project::STATUS_DRAFT
            && ($status === Project::STATUS_ACTIVE || $status === Project::STATUS_CLOSED))
            || ($currentStatus === Project::STATUS_ACTIVE && $status === Project::STATUS_CLOSED);

        if (! $allowed) {
            throw new DomainException('PROJECT_STATUS_INVALID_TRANSITION');
        }

        return $status;
    }

    private function assertValidDateRange(mixed $startDate, mixed $endDate): void
    {
        $start = $this->dateString($startDate);
        $end = $this->dateString($endDate);

        if ($start !== null && $end !== null && $end < $start) {
            throw ValidationException::withMessages([
                'end_date' => ['Tanggal selesai proyek harus setelah atau sama dengan tanggal mulai.'],
            ]);
        }
    }

    private function dateString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeAttributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(self::FILLABLE));

        foreach (['company_id', 'branch_id', 'client_id', 'project_manager_id'] as $foreignKey) {
            if (array_key_exists($foreignKey, $attributes)) {
                $attributes[$foreignKey] = $attributes[$foreignKey] === null || $attributes[$foreignKey] === ''
                    ? $attributes[$foreignKey]
                    : (int) $attributes[$foreignKey];
            }
        }

        foreach (['estimated_value', 'start_date', 'end_date'] as $nullableField) {
            if (array_key_exists($nullableField, $attributes) && $attributes[$nullableField] === '') {
                $attributes[$nullableField] = null;
            }
        }

        return $attributes;
    }
}
