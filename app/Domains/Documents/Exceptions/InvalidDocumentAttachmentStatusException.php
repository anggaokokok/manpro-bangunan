<?php

namespace App\Domains\Documents\Exceptions;

use DomainException;
use InvalidArgumentException;

/**
 * Transisi status lampiran yang tidak sah (ruling Task 7): status saat ini
 * tidak dapat di-approve / di-reject oleh service. Kode stabil menjadi
 * message exception sekaligus errorCode()/getCode(), mengikuti pola
 * DomainException berkode string pada service Platform (Task 5/6).
 */
class InvalidDocumentAttachmentStatusException extends DomainException
{
    public const CODE_NOT_APPROVABLE = 'ATTACHMENT_NOT_APPROVABLE';

    public const CODE_NOT_REJECTABLE = 'ATTACHMENT_NOT_REJECTABLE';

    /**
     * @var list<string>
     */
    private const CODES = [self::CODE_NOT_APPROVABLE, self::CODE_NOT_REJECTABLE];

    private readonly string $errorCode;

    public function __construct(string $errorCode)
    {
        if (! in_array($errorCode, self::CODES, true)) {
            throw new InvalidArgumentException("Kode status lampiran tidak dikenal: {$errorCode}");
        }

        $this->errorCode = $errorCode;

        parent::__construct($errorCode);
        $this->code = $errorCode;
    }

    public static function notApprovable(): self
    {
        return new self(self::CODE_NOT_APPROVABLE);
    }

    public static function notRejectable(): self
    {
        return new self(self::CODE_NOT_REJECTABLE);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
