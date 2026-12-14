<?php

namespace App\Domains\Notifications\Policies;

use App\Domains\Master\Models\User;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Gerbang baca log notifikasi: permission view + baca lenient
 * withinReadScope terhadap record (company dari subjek log,
 * platform tanpa filter). Tidak ada ability tulis — pembuatan
 * log hanya lewat NotificationDispatcher.
 */
class NotificationLogPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('notifications.notification-logs.view');
    }

    public function view(User $user, NotificationLog $notificationLog): bool
    {
        return $this->viewAny($user) && $this->withinReadScope($user, $notificationLog);
    }
}
