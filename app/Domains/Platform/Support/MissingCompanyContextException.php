<?php

namespace App\Domains\Platform\Support;

use DomainException;

/**
 * Konteks company tidak tersedia saat operasi yang wajib ter-scope company
 * dijalankan (mis. DocumentAttachmentService::attach()).
 *
 * Dilempar eksplisit agar kegagalan tidak diam-diam menghasilkan baris
 * company_id null yang hanya terlihat aktor platform.
 */
class MissingCompanyContextException extends DomainException
{
    public const CODE = 'COMPANY_CONTEXT_MISSING';

    public function __construct()
    {
        parent::__construct(self::CODE);
        $this->code = self::CODE;
    }
}
