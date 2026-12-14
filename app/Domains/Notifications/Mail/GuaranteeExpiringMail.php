<?php

namespace App\Domains\Notifications\Mail;

use App\Domains\Contract\Models\ContractGuarantee;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Peringatan jaminan kontrak: hanya nomor/kode konteks jaminan
 * (id, jenis, tanggal berakhir, status terhitung) — tidak memuat
 * data keuangan apa pun (nominal jaminan tidak ditampilkan).
 */
class GuaranteeExpiringMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public ContractGuarantee $guarantee,
        public string $status,
    ) {
        // Nilai sama dengan envelope(): properti langsung agar
        // subject juga terbaca saat mailable diinspeksi fake test.
        $this->subject = 'Peringatan jaminan kontrak';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Peringatan jaminan kontrak',
        );
    }

    public function content(): Content
    {
        $expiresOn = $this->guarantee->getAttribute('expires_on');

        return new Content(
            view: 'emails.notifications.guarantee-expiring',
            with: [
                'guarantee' => $this->guarantee,
                'status' => $this->status,
                'guaranteeType' => $this->guarantee->getAttribute('type'),
                'expiresOn' => $expiresOn instanceof DateTimeInterface
                    ? $expiresOn->format('Y-m-d')
                    : (string) $expiresOn,
            ],
        );
    }
}
