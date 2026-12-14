<?php

namespace App\Domains\Notifications\Drivers;

use App\Domains\Notifications\Contracts\WhatsAppGateway;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Driver HTTP gateway WhatsApp: membaca base-url/token/timeout
 * dari config('services.whatsapp') (env operator) pada setiap
 * pengiriman; tidak ada kredensial di kode.
 *
 * Base kosong -> DomainException('WHATSAPP_NOT_CONFIGURED');
 * respons non-2xx -> DomainException('WHATSAPP_SEND_FAILED');
 * kegagalan transport (ConnectionException) diteruskan apa adanya
 * sebagai Throwable untuk dicatat dispatcher sebagai log failed.
 */
class HttpWhatsAppGateway implements WhatsAppGateway
{
    public function send(string $to, string $message): void
    {
        $baseUrl = trim((string) config('services.whatsapp.base_url', ''));

        if ($baseUrl === '') {
            throw new DomainException('WHATSAPP_NOT_CONFIGURED');
        }

        $token = (string) config('services.whatsapp.token', '');
        $timeout = (int) config('services.whatsapp.timeout', 10);
        if ($timeout <= 0) {
            $timeout = 10;
        }

        /** @throws ConnectionException */
        $response = Http::withToken($token)
            ->timeout($timeout)
            ->acceptJson()
            ->post(rtrim($baseUrl, '/').'/messages', [
                'to' => $to,
                'message' => $message,
            ]);

        if (! $response->successful()) {
            throw new DomainException('WHATSAPP_SEND_FAILED');
        }
    }
}
