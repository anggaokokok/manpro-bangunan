<?php

namespace App\Domains\Platform\Audit\Support;

/**
 * Mendaftarkan AuditableObserver generik pada model.
 *
 * Prinsip satu baris audit per perubahan bisnis: bila sebuah transisi
 * sudah diaudit secara eksplisit oleh service/event domain (mis. event
 * submitted/approved pada task attachment/approval), pemanggil menandai
 * instance dengan suppressNextAuditLog() sebelum perubahan disimpan agar
 * observer tidak menulis baris generik kedua untuk perubahan yang sama.
 * Penandaan hanya berlaku untuk satu event audit berikutnya pada instance
 * tersebut, lalu otomatis kembali aktif.
 */
trait HasAuditLog
{
    protected bool $suppressNextAuditLog = false;

    protected static function bootHasAuditLog(): void
    {
        static::observe(AuditableObserver::class);
    }

    /**
     * Tandai perubahan berikutnya pada instance ini agar tidak diaudit oleh
     * observer generik (transisi tersebut diaudit eksplisit oleh pemanggil).
     */
    public function suppressNextAuditLog(): static
    {
        $this->suppressNextAuditLog = true;

        return $this;
    }

    /**
     * Baca sekaligus konsumsi penandaan suppressNextAuditLog(). Dipakai
     * AuditableObserver agar penandaan hanya menekan satu baris generik.
     */
    public function consumeAuditLogSuppression(): bool
    {
        $suppressed = $this->suppressNextAuditLog;
        $this->suppressNextAuditLog = false;

        return $suppressed;
    }
}
