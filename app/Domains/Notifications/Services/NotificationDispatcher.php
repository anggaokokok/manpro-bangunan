<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Master\Models\User;
use App\Domains\Notifications\Contracts\WhatsAppGateway;
use App\Domains\Notifications\Mail\ApprovalSlaBreachedMail;
use App\Domains\Notifications\Mail\GuaranteeExpiringMail;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\MailMessage;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Satu-satunya jalan pembuatan NotificationLog: semua pengiriman
 * (email/WhatsApp) lewat dispatcher ini.
 *
 * Semantik dikunci: dispatcher tidak pernah melempar Throwable
 * dari channel — sukses tercatat sent (+sent_at), gagal tercatat
 * failed (+error_message terpotong 255 char), penerima kosong
 * tercatat skipped tanpa memanggil channel. Kegagalan channel
 * karena itu tidak pernah menggagalkan transaksi bisnis pemicu.
 *
 * company_id/branch_id log diturunkan dari subjek pemicu bila
 * subjek adalah Model berkolom itu (approval/jaminan), selain itu
 * dari aktor bila terisi se-company, selain itu wajib dari
 * payload['company_id'] pemanggil — bukan dari konteks ambient
 * yang dapat salah company. Bila ketiganya gagal, dispatcher
 * melempar DomainException('NOTIFICATION_COMPANY_REQUIRED'):
 * kegagalan tulis log adalah bug pemanggil dan tidak ditelan
 * diam-diam (ruling P-9/P-10). Pembuatan log tidak dibungkus
 * transaksi pemanggil secara paksa (jalur normal scan-command).
 */
class NotificationDispatcher
{
    public function __construct(
        private WhatsAppGateway $whatsAppGateway,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function notifyEmail(string $type, string $recipient, string $message, ?object $subject, array $payload, ?int $actorId): NotificationLog
    {
        if (trim($recipient) === '') {
            return $this->writeLog(NotificationLog::CHANNEL_EMAIL, $type, $recipient, NotificationLog::STATUS_SKIPPED, null, $subject, $payload, $actorId);
        }

        try {
            $this->sendEmail($type, $recipient, $message, $subject, $payload);
        } catch (Throwable $channelError) {
            return $this->writeLog(NotificationLog::CHANNEL_EMAIL, $type, $recipient, NotificationLog::STATUS_FAILED, $this->truncateError($channelError), $subject, $payload, $actorId);
        }

        return $this->writeLog(NotificationLog::CHANNEL_EMAIL, $type, $recipient, NotificationLog::STATUS_SENT, null, $subject, $payload, $actorId, true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function notifyWhatsApp(string $type, string $recipient, string $message, ?object $subject, array $payload, ?int $actorId): NotificationLog
    {
        if (trim($recipient) === '') {
            return $this->writeLog(NotificationLog::CHANNEL_WHATSAPP, $type, $recipient, NotificationLog::STATUS_SKIPPED, null, $subject, $payload, $actorId);
        }

        try {
            $this->whatsAppGateway->send($recipient, $message);
        } catch (Throwable $channelError) {
            return $this->writeLog(NotificationLog::CHANNEL_WHATSAPP, $type, $recipient, NotificationLog::STATUS_FAILED, $this->truncateError($channelError), $subject, $payload, $actorId);
        }

        return $this->writeLog(NotificationLog::CHANNEL_WHATSAPP, $type, $recipient, NotificationLog::STATUS_SENT, null, $subject, $payload, $actorId, true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function notifyEmailToUser(string $type, User $recipient, string $message, ?object $subject, array $payload, ?int $actorId): NotificationLog
    {
        $email = trim((string) ($recipient->getAttribute('email') ?? ''));

        return $this->notifyEmail($type, $email, $message, $subject, $payload, $actorId);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendEmail(string $type, string $recipient, string $message, ?object $subject, array $payload): void
    {
        if ($subject instanceof ApprovalRequest && $type === NotificationLog::TYPE_APPROVAL_SLA_BREACHED) {
            $role = (string) ($payload['role_name'] ?? $payload['role'] ?? '');
            Mail::to($recipient)->send(new ApprovalSlaBreachedMail($subject, $role));

            return;
        }

        $guaranteeTypes = [NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON, NotificationLog::TYPE_GUARANTEE_EXPIRED];
        if ($subject instanceof ContractGuarantee && in_array($type, $guaranteeTypes, true)) {
            $status = (string) ($payload['guarantee_status'] ?? $subject->guaranteeStatus(new DateTimeImmutable));
            Mail::to($recipient)->send(new GuaranteeExpiringMail($subject, $status));

            return;
        }

        Mail::raw($message, static function (MailMessage $mail) use ($recipient): void {
            $mail->to($recipient)->subject('Notifikasi ManPro');
        });
    }

    /**
     * Tulis satu baris log. Kegagalan tulis (termasuk company tak
     * dapat ditentukan) sengaja dibiarkan meledak sebagai bug
     * pemanggil — tidak ditelan diam-diam.
     *
     * @param  array<string, mixed>  $payload
     */
    private function writeLog(
        string $channel,
        string $type,
        string $recipient,
        string $status,
        ?string $errorMessage,
        ?object $subject,
        array $payload,
        ?int $actorId,
        bool $sentSuccessfully = false,
    ): NotificationLog {
        [$companyId, $branchId] = $this->resolveCompanyBranch($subject, $payload, $actorId);
        [$subjectType, $subjectId] = $this->resolveSubjectMorph($subject);

        return NotificationLog::create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'channel' => $channel,
            'type' => $type,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'recipient' => $recipient,
            'payload' => $payload,
            'status' => $status,
            'error_message' => $errorMessage,
            'actor_id' => $actorId,
            'sent_at' => $sentSuccessfully ? now() : null,
        ]);
    }

    /**
     * Urutan wajib: subjek pemicu, lalu aktor se-company, lalu
     * payload pemanggil. Konteks ambient CompanyContext sengaja
     * tidak dipakai (bisa salah company untuk subjek lintas).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: ?int}
     */
    private function resolveCompanyBranch(?object $subject, array $payload, ?int $actorId): array
    {
        if ($subject instanceof Model) {
            $companyId = $subject->getAttribute('company_id');
            if ($companyId !== null && $companyId !== '') {
                $branchId = $subject->getAttribute('branch_id');

                return [(int) $companyId, $branchId !== null && $branchId !== '' ? (int) $branchId : null];
            }
        }

        if ($actorId !== null) {
            $actor = User::query()->withoutGlobalScopes()->find($actorId);
            $actorCompanyId = $actor?->getAttribute('company_id');
            if ($actor !== null && $actorCompanyId !== null && $actorCompanyId !== '') {
                $actorBranchId = $actor->getAttribute('branch_id');

                return [(int) $actorCompanyId, $actorBranchId !== null && $actorBranchId !== '' ? (int) $actorBranchId : null];
            }
        }

        $payloadCompanyId = $payload['company_id'] ?? null;
        if ($payloadCompanyId !== null && $payloadCompanyId !== '' && is_numeric($payloadCompanyId)) {
            $payloadBranchId = $payload['branch_id'] ?? null;

            return [
                (int) $payloadCompanyId,
                $payloadBranchId !== null && $payloadBranchId !== '' && is_numeric($payloadBranchId) ? (int) $payloadBranchId : null,
            ];
        }

        throw new DomainException('NOTIFICATION_COMPANY_REQUIRED');
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private function resolveSubjectMorph(?object $subject): array
    {
        if ($subject instanceof Model) {
            $key = $subject->getKey();

            return [$subject->getMorphClass(), $key !== null ? (int) $key : null];
        }

        if ($subject !== null) {
            return [$subject::class, null];
        }

        return [null, null];
    }

    private function truncateError(Throwable $error): string
    {
        $message = trim($error->getMessage());

        if ($message === '') {
            $message = $error::class;
        }

        return mb_substr($message, 0, 255);
    }
}
