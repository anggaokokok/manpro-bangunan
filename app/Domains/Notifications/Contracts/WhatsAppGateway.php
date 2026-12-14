<?php

namespace App\Domains\Notifications\Contracts;

/**
 * Gerbang pengiriman WhatsApp yang dapat ditukar drivernya
 * (HTTP sungguhan di produksi, fake di test) tanpa mengubah
 * pemanggil — dispatcher hanya bergantung pada kontrak ini.
 */
interface WhatsAppGateway
{
    public function send(string $to, string $message): void;
}
