<?php

namespace App\Services\Governance;

use App\Events\InboxUpdated;
use App\Models\User;

/**
 * Notifications. Only the "Needs you" inbox notifies; Web Push carries no content.
 * The push transport is bound in AppServiceProvider (WebPushSender) and may be a no-op without VAPID keys.
 */
class Notifier
{
    public function __construct(protected ?PushSender $push = null) {}

    public function notify(User $user, string $internalNote = ''): void
    {
        $count = $user->approvals()->where('status', 'pending')->count();
        InboxUpdated::dispatch($user->id, $count);
        $this->push?->send($user, $count === 1 ? '1 approval waiting' : "{$count} approvals waiting");
    }
}
