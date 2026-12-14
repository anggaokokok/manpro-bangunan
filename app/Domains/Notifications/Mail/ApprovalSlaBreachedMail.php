<?php

namespace App\Domains\Notifications\Mail;

use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Pengingat SLA approval: hanya nomor/kode konteks pengajuan
 * (id, subjek, tanggal pengajuan, peran langkah berjalan) —
 * tidak memuat data keuangan apa pun.
 */
class ApprovalSlaBreachedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public ApprovalRequest $request,
        public string $role,
    ) {
        // Nilai sama dengan envelope(): properti langsung agar
        // subject juga terbaca saat mailable diinspeksi fake test.
        $this->subject = 'Pengingat SLA approval';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Pengingat SLA approval',
        );
    }

    public function content(): Content
    {
        $submittedAt = $this->request->getAttribute('submitted_at');

        return new Content(
            view: 'emails.notifications.approval-sla-breached',
            with: [
                'approvalRequest' => $this->request,
                'role' => $this->role,
                'subjectType' => $this->request->getAttribute('subject_type'),
                'subjectId' => $this->request->getAttribute('subject_id'),
                'submittedAt' => $submittedAt instanceof DateTimeInterface
                    ? $submittedAt->format('Y-m-d H:i:s')
                    : (string) $submittedAt,
            ],
        );
    }
}
