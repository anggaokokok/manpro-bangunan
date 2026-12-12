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
            $this->withoutHiddenAttributes($model, $model->getAttributes()),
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

        $changes = $this->withoutHiddenAttributes($model, $model->getChanges());

        if ($changes === []) {
            return;
        }

        // Cabang eksplisit Task 10: perubahan yang satu-satunya atribut
        // bisnisnya adalah is_critical (mengabaikan updated_at mekanis)
        // ditulis sebagai satu event criticality_changed — bukan baris
        // updated generik (prinsip satu baris per perubahan bisnis).
        $businessChanges = array_diff_key($changes, ['updated_at' => true]);
        $isCriticalityOnly = array_keys($businessChanges) === ['is_critical'];
        $event = $isCriticalityOnly ? 'criticality_changed' : 'updated';
        $payloadChanges = $isCriticalityOnly ? $businessChanges : $changes;

        $before = array_intersect_key($model->getOriginal(), $payloadChanges);

        $this->logger()->log(
            $event,
            $model->getMorphClass(),
            (int) $model->getKey(),
            $before,
            $payloadChanges,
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
            $this->withoutHiddenAttributes($model, $model->getAttributes()),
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

    /**
     * Payload audit tidak boleh memuat atribut $hidden model subjek
     * (kredensial); penyaringan sentral di titik generate payload ini
     * berlaku untuk created/updated/deleted semua model beraudit.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function withoutHiddenAttributes(Model $model, array $attributes): array
    {
        return array_diff_key($attributes, array_flip($model->getHidden()));
    }
}
