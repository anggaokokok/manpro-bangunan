<?php

namespace App\Domains\Platform\Audit\Support;

use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Support\CompanyContext;
use Illuminate\Database\Eloquent\Model;

class AuditableObserver
{
    public function created(Model $model): void
    {
        if ($this->consumeSuppression($model)) {
            return;
        }

        $this->logger()->log(
            'created',
            $model->getMorphClass(),
            (int) $model->getKey(),
            null,
            $model->getAttributes(),
            $this->actorId(),
        );
    }

    public function updated(Model $model): void
    {
        // Soft-delete mengubah deleted_at lewat jalur update sebelum event
        // deleted menyusul; baris deleted adalah satu-satunya baris audit
        // untuk perubahan itu (satu baris per perubahan bisnis). Pemeriksaan
        // ini mendahului konsumsi suppression agar penandaan tetap berlaku
        // untuk event deleted.
        if ($this->isSoftDeleted($model)) {
            return;
        }

        if ($this->consumeSuppression($model)) {
            return;
        }

        $changes = $model->getChanges();

        if ($changes === []) {
            return;
        }

        $before = array_intersect_key($model->getOriginal(), $changes);

        $this->logger()->log(
            'updated',
            $model->getMorphClass(),
            (int) $model->getKey(),
            $before,
            $changes,
            $this->actorId(),
        );
    }

    public function deleted(Model $model): void
    {
        if ($this->consumeSuppression($model)) {
            return;
        }

        $this->logger()->log(
            'deleted',
            $model->getMorphClass(),
            (int) $model->getKey(),
            $model->getAttributes(),
            null,
            $this->actorId(),
        );
    }

    private function logger(): AuditLogger
    {
        return app(AuditLogger::class);
    }

    private function actorId(): ?int
    {
        $user = app(CompanyContext::class)->user();

        return $user !== null ? (int) $user->getAuthIdentifier() : null;
    }

    private function consumeSuppression(Model $model): bool
    {
        return method_exists($model, 'consumeAuditLogSuppression')
            && $model->consumeAuditLogSuppression();
    }

    private function isSoftDeleted(Model $model): bool
    {
        return method_exists($model, 'trashed') && $model->trashed();
    }
}
