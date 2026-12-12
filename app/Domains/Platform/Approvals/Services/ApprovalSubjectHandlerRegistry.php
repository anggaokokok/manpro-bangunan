<?php

namespace App\Domains\Platform\Approvals\Services;

/**
 * Registry singleton handler finalisasi per subject_type (Task 1 Tahap 2).
 *
 * handlerFor mengembalikan null bila tidak ada handler terdaftar
 * untuk subject_type itu; ApprovalService lalu jatuh ke arm
 * DocumentAttachment existing, atau no-op untuk subjek lain.
 */
class ApprovalSubjectHandlerRegistry
{
    /**
     * @var array<string, ApprovalSubjectHandler>
     */
    private array $handlers = [];

    public function register(string $subjectType, ApprovalSubjectHandler $handler): void
    {
        $this->handlers[$subjectType] = $handler;
    }

    public function handlerFor(string $subjectType): ?ApprovalSubjectHandler
    {
        return $this->handlers[$subjectType] ?? null;
    }
}
