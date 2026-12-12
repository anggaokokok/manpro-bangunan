<?php

namespace App\Domains\Platform\Approvals\Services;

use App\Domains\Platform\Approvals\Models\ApprovalChainConfig;
use App\Domains\Platform\Support\CompanyContext;
use DomainException;
use Illuminate\Validation\ValidationException;

/**
 * Resolusi dan penulisan konfigurasi rantai persetujuan.
 *
 * Resolusi: konfigurasi aktif untuk cabang yang cocok didahulukan,
 * lalu konfigurasi level company (branch null); tidak ada yang aktif
 * berarti fail-closed APPROVAL_CHAIN_NOT_CONFIGURED. Lookup memakai
 * kolom bantu branch_key kanonis Task 8 ((string) id / 'ALL').
 */
class ApprovalConfigService
{
    public function __construct(
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * @return list<array{role: string, label: string}>
     *
     * @throws DomainException APPROVAL_CHAIN_NOT_CONFIGURED bila tidak ada konfigurasi aktif untuk scope itu
     */
    public function resolveSteps(string $subjectKey, int $companyId, ?int $branchId): array
    {
        $candidates = $branchId !== null
            ? [ApprovalChainConfig::branchKeyFor($branchId), ApprovalChainConfig::branchKeyFor(null)]
            : [ApprovalChainConfig::branchKeyFor(null)];

        foreach (array_values(array_unique($candidates)) as $branchKey) {
            /** @var ApprovalChainConfig|null $config */
            $config = ApprovalChainConfig::query()
                ->where('company_id', $companyId)
                ->where('branch_key', $branchKey)
                ->where('subject_key', $subjectKey)
                ->where('is_active', true)
                ->first();

            if ($config !== null) {
                $steps = $this->normalizeSteps(is_array($config->steps) ? $config->steps : []);

                if ($steps !== []) {
                    return $steps;
                }
            }
        }

        throw new DomainException('APPROVAL_CHAIN_NOT_CONFIGURED');
    }

    /**
     * Tulis konfigurasi level company (branch null, is_active true)
     * untuk satu subject_key; baris yang sudah ada pada scope itu
     * diperbarui.
     *
     * @param  list<array{role?: mixed, label?: mixed}>  $steps
     *
     * @throws ValidationException Bila steps kosong atau ada langkah tanpa role
     */
    public function seedDefault(string $subjectKey, int $companyId, array $steps): ApprovalChainConfig
    {
        $normalized = $this->normalizeSteps($steps);

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'steps' => ['Rantai persetujuan wajib memiliki minimal satu langkah dengan peran.'],
            ]);
        }

        $contextUserId = $this->companyContext->user()?->getAuthIdentifier();

        return $this->companyContext->runWith(
            $companyId,
            null,
            $contextUserId !== null ? (int) $contextUserId : null,
            static function () use ($subjectKey, $companyId, $normalized): ApprovalChainConfig {
                /** @var ApprovalChainConfig $config */
                $config = ApprovalChainConfig::query()
                    ->where('company_id', $companyId)
                    ->where('branch_key', ApprovalChainConfig::branchKeyFor(null))
                    ->where('subject_key', $subjectKey)
                    ->first() ?? new ApprovalChainConfig;

                $config->fill([
                    'company_id' => $companyId,
                    'branch_id' => null,
                    'subject_key' => $subjectKey,
                    'steps' => $normalized,
                    'is_active' => true,
                ]);
                $config->save();

                return $config;
            },
        );
    }

    /**
     * Normalisasi langkah mentah menjadi list {role, label}: langkah
     * tanpa role dibuang; label kosong memakai nama peran.
     *
     * @param  array<mixed>  $steps
     * @return list<array{role: string, label: string}>
     */
    private function normalizeSteps(array $steps): array
    {
        $normalized = [];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $role = isset($step['role']) && is_string($step['role']) ? trim($step['role']) : '';

            if ($role === '') {
                continue;
            }

            $label = isset($step['label']) && is_string($step['label']) && trim($step['label']) !== ''
                ? trim($step['label'])
                : $role;

            $normalized[] = ['role' => $role, 'label' => $label];
        }

        return $normalized;
    }
}
