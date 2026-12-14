<?php

namespace App\Domains\Notifications\Drivers;

use App\Domains\Notifications\Contracts\WhatsAppGateway;
use RuntimeException;

/**
 * Driver palsu untuk test: mencatat pengiriman sukses ke properti
 * publik dan dapat disiapkan gagal sekali berikutnya lewat
 * failNextWith() — tanpa HTTP nyata keluar dari test.
 */
class FakeWhatsAppGateway implements WhatsAppGateway
{
    /**
     * Pengiriman sukses: list berisi ['to' => string, 'message' => string].
     *
     * @var list<array{to: string, message: string}>
     */
    public array $sent = [];

    private ?string $nextFailureMessage = null;

    /**
     * Siapkan kegagalan sekali berikutnya dengan pesan RuntimeException ini.
     */
    public function failNextWith(string $message): void
    {
        $this->nextFailureMessage = $message;
    }

    public function send(string $to, string $message): void
    {
        if ($this->nextFailureMessage !== null) {
            $failure = $this->nextFailureMessage;
            $this->nextFailureMessage = null;

            throw new RuntimeException($failure);
        }

        $this->sent[] = ['to' => $to, 'message' => $message];
    }
}
