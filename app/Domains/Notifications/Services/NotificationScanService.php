<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Master\Models\User;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Scan sistem lintas-company (pekerjaan command, bukan hook
 * transaksi bisnis): pengingat SLA approval yang Pending melewati
 * ambang config, dan peringatan jaminan yang ExpiringSoon/Expired
 * menurut ContractGuarantee::guaranteeStatus() existing.
 *
 * CompanyContext global dilepas (withoutGlobalScopes pola service
 * existing); log tetap per-company subjeknya. Dedup per subjek +
 * penerima + kanal (+ payload expires_on untuk jaminan) membuat
 * scan berulang tidak mengulang notifikasi yang sudah sent.
 * Kegagalan per-penerima tidak pernah melempar dari scan karena
 * dispatcher menelan kegagalan channel; kegagalan query fatal
 * tetap meledak sebagai bug.
 */
class NotificationScanService
{
    public function __construct(
        private NotificationDispatcher $dispatcher,
        private ApprovalService $approvals,
    ) {}

    /**
     * @return array{scanned: int, sent: int, skipped: int, failed: int}
     */
    public function scanApprovalSla(DateTimeImmutable $asOf): array
    {
        $counts = ['scanned' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0];
        $threshold = $asOf->modify('-'.$this->slaHours().' hours');

        $requests = ApprovalRequest::query()
            ->withoutGlobalScopes()
            ->where('status', ApprovalRequest::STATUS_PENDING)
            ->where('submitted_at', '<=', $threshold->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->get();

        foreach ($requests as $request) {
            $counts['scanned']++;
            $this->scanApprovalRequest($request, $counts);
        }

        return $counts;
    }

    /**
     * @return array{scanned: int, sent: int, skipped: int, failed: int}
     */
    public function scanGuarantees(DateTimeImmutable $asOf): array
    {
        $counts = ['scanned' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0];
        $limitDate = (new DateTimeImmutable($asOf->format('Y-m-d')))->modify('+30 days')->format('Y-m-d');

        // withoutGlobalScopes ikut melepas SoftDeletingScope, jadi
        // whereNull('deleted_at') eksplisit menolak jaminan terarsip.
        $guarantees = ContractGuarantee::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereDate('expires_on', '<=', $limitDate)
            ->orderBy('id')
            ->get();

        foreach ($guarantees as $guarantee) {
            $status = $guarantee->guaranteeStatus($asOf);
            if ($status === 'Active') {
                continue;
            }

            $counts['scanned']++;
            $this->scanGuarantee($guarantee, $status, $counts);
        }

        return $counts;
    }

    /**
     * @param  array{scanned: int, sent: int, skipped: int, failed: int}  $counts
     */
    private function scanApprovalRequest(ApprovalRequest $request, array &$counts): void
    {
        $step = $this->approvals->currentStep((int) $request->getKey());
        $roleName = $step?->getAttribute('role_name');
        $roleName = $roleName !== null && $roleName !== '' ? (string) $roleName : null;

        $payload = [
            'role_name' => $roleName,
            'step_order' => $step !== null ? (int) $step->getAttribute('step_order') : null,
            'submitted_at' => $this->formatDateTime($request->getAttribute('submitted_at')),
            'subject_type' => $request->getAttribute('subject_type'),
            'subject_id' => $request->getAttribute('subject_id') !== null ? (int) $request->getAttribute('subject_id') : null,
        ];
        $message = 'Pengingat SLA approval: pengajuan #'.$request->getKey()
            .' menunggu langkah '.($roleName ?? '-')
            .' sejak '.$payload['submitted_at'].'.';

        foreach ($this->approvalRecipients($request, $roleName) as $recipient) {
            $this->notifyApprovalEmail($request, $recipient, $message, $payload, $counts);
        }

        $this->notifyApprovalWhatsApp($request, $roleName, $message, $payload, $counts);
    }

    /**
     * Penerima email unik per pengajuan: submitted_by + seluruh
     * user aktif se-company ber-role langkah berjalan.
     *
     * @return Collection<int, User>
     */
    private function approvalRecipients(ApprovalRequest $request, ?string $roleName): Collection
    {
        /** @var array<int, User> $byId */
        $byId = [];

        $submittedById = $request->getAttribute('submitted_by');
        if ($submittedById !== null && $submittedById !== '') {
            $submitter = User::query()->withoutGlobalScopes()->find((int) $submittedById);
            if ($submitter !== null) {
                $byId[(int) $submitter->getKey()] = $submitter;
            }
        }

        $companyId = $request->getAttribute('company_id');
        if ($roleName !== null && $companyId !== null && $companyId !== '') {
            $roleUsers = User::query()
                ->withoutGlobalScopes()
                ->where('company_id', (int) $companyId)
                ->where('is_active', true)
                ->whereHas('roles', static fn (Builder $query): Builder => $query->where('roles.name', $roleName))
                ->get();

            foreach ($roleUsers as $roleUser) {
                $byId[(int) $roleUser->getKey()] = $roleUser;
            }
        }

        return new Collection(array_values($byId));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{scanned: int, sent: int, skipped: int, failed: int}  $counts
     */
    private function notifyApprovalEmail(ApprovalRequest $request, User $recipient, string $message, array $payload, array &$counts): void
    {
        $email = trim((string) ($recipient->getAttribute('email') ?? ''));

        if ($email !== '' && $this->sentLogExists(NotificationLog::TYPE_APPROVAL_SLA_BREACHED, $request, NotificationLog::CHANNEL_EMAIL, $email)) {
            $counts['skipped']++;

            return;
        }

        $log = $this->dispatcher->notifyEmailToUser(
            NotificationLog::TYPE_APPROVAL_SLA_BREACHED,
            $recipient,
            $message,
            $request,
            $payload,
            null,
        );
        $this->tally($counts, (string) $log->getAttribute('status'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{scanned: int, sent: int, skipped: int, failed: int}  $counts
     */
    private function notifyApprovalWhatsApp(ApprovalRequest $request, ?string $roleName, string $message, array $payload, array &$counts): void
    {
        if ($roleName === null) {
            return;
        }

        $phones = config('manpro.whatsapp_sla_phones', []);
        if (! is_array($phones) || ! isset($phones[$roleName])) {
            return;
        }

        $phone = trim((string) $phones[$roleName]);
        if ($phone === '') {
            return;
        }

        if ($this->sentLogExists(NotificationLog::TYPE_APPROVAL_SLA_BREACHED, $request, NotificationLog::CHANNEL_WHATSAPP, $phone)) {
            $counts['skipped']++;

            return;
        }

        $log = $this->dispatcher->notifyWhatsApp(
            NotificationLog::TYPE_APPROVAL_SLA_BREACHED,
            $phone,
            $message,
            $request,
            $payload,
            null,
        );
        $this->tally($counts, (string) $log->getAttribute('status'));
    }

    /**
     * @param  array{scanned: int, sent: int, skipped: int, failed: int}  $counts
     */
    private function scanGuarantee(ContractGuarantee $guarantee, string $status, array &$counts): void
    {
        $type = $status === 'Expired'
            ? NotificationLog::TYPE_GUARANTEE_EXPIRED
            : NotificationLog::TYPE_GUARANTEE_EXPIRING_SOON;
        $expiresOn = $this->formatDate($guarantee->getAttribute('expires_on'));

        $projectManager = $this->projectManagerFor($guarantee);
        if ($projectManager === null) {
            // PM kosong/nonaktif/email kosong: skipped tanpa log
            // channel — tidak ada penerima sah untuk dicatat.
            $counts['skipped']++;

            return;
        }

        $email = trim((string) ($projectManager->getAttribute('email') ?? ''));
        if ($this->guaranteeSentLogExists($type, $guarantee, $email, $expiresOn)) {
            $counts['skipped']++;

            return;
        }

        $payload = [
            'expires_on' => $expiresOn,
            'guarantee_status' => $status,
            'guarantee_type' => $guarantee->getAttribute('type'),
            'contract_id' => (int) $guarantee->getAttribute('contract_id'),
        ];
        $message = 'Peringatan jaminan kontrak #'.$guarantee->getKey()
            .' berakhir pada '.$expiresOn.' (status '.$status.').';

        $log = $this->dispatcher->notifyEmailToUser($type, $projectManager, $message, $guarantee, $payload, null);
        $this->tally($counts, (string) $log->getAttribute('status'));
    }

    /**
     * PM proyek kontrak jaminan: user aktif ber-email terisi;
     * selain itu null (scan menghitungnya skipped tanpa log).
     */
    private function projectManagerFor(ContractGuarantee $guarantee): ?User
    {
        // withoutGlobalScopes ikut melepas SoftDeletingScope, jadi
        // whereNull('deleted_at') eksplisit menolak baris terarsip.
        $contract = Contract::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $guarantee->getAttribute('contract_id'));
        if ($contract === null) {
            return null;
        }

        $project = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->find((int) $contract->getAttribute('project_id'));
        if ($project === null) {
            return null;
        }

        $managerId = $project->getAttribute('project_manager_id');
        if ($managerId === null || $managerId === '') {
            return null;
        }

        $manager = User::query()->withoutGlobalScopes()->find((int) $managerId);
        if ($manager === null || ! (bool) $manager->getAttribute('is_active')) {
            return null;
        }

        if (trim((string) ($manager->getAttribute('email') ?? '')) === '') {
            return null;
        }

        return $manager;
    }

    private function sentLogExists(string $type, Model $subject, string $channel, string $recipient): bool
    {
        return NotificationLog::query()
            ->withoutGlobalScopes()
            ->where('type', $type)
            ->where('channel', $channel)
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', (int) $subject->getKey())
            ->where('recipient', $recipient)
            ->where('status', NotificationLog::STATUS_SENT)
            ->exists();
    }

    /**
     * Dedup jaminan dibandingkan di PHP atas kandidat log subjek
     * itu: payload.expires_on harus sama dengan expires_on
     * guarantee saat ini (episode baru sah terkirim lagi).
     */
    private function guaranteeSentLogExists(string $type, ContractGuarantee $guarantee, string $recipient, string $expiresOn): bool
    {
        $candidates = NotificationLog::query()
            ->withoutGlobalScopes()
            ->where('type', $type)
            ->where('channel', NotificationLog::CHANNEL_EMAIL)
            ->where('subject_type', $guarantee->getMorphClass())
            ->where('subject_id', (int) $guarantee->getKey())
            ->where('recipient', $recipient)
            ->where('status', NotificationLog::STATUS_SENT)
            ->get();

        foreach ($candidates as $candidate) {
            $payload = $candidate->getAttribute('payload');
            $payloadExpiresOn = is_array($payload) ? (string) ($payload['expires_on'] ?? '') : '';

            if ($payloadExpiresOn === $expiresOn) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{scanned: int, sent: int, skipped: int, failed: int}  $counts
     */
    private function tally(array &$counts, string $status): void
    {
        if ($status === NotificationLog::STATUS_SENT) {
            $counts['sent']++;
        } elseif ($status === NotificationLog::STATUS_FAILED) {
            $counts['failed']++;
        } elseif ($status === NotificationLog::STATUS_SKIPPED) {
            $counts['skipped']++;
        }
    }

    private function slaHours(): int
    {
        return (int) config('manpro.approval_sla_hours', 48);
    }

    private function formatDateTime(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }

    private function formatDate(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return (string) $value;
    }
}
