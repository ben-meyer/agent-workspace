<?php

namespace App\Services\Collaboration;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Governance\PushSender;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Content-free Web Push: the payload carries a title and the inbox URL only. A no-op without VAPID keys.
 */
class WebPushSender implements PushSender
{
    public function isConfigured(): bool
    {
        return filled(config('services.webpush.public_key')) && filled(config('services.webpush.private_key'));
    }

    public function send(User $user, string $title): void
    {
        if (! $this->isConfigured()) {
            return;
        }
        $subscriptions = $user->pushSubscriptions()->get();
        if ($subscriptions->isEmpty()) {
            return;
        }

        try {
            $webPush = $this->client();
            $payload = json_encode(['title' => $title, 'url' => '/inbox']);
            foreach ($subscriptions as $s) {
                $webPush->queueNotification($this->subscription($s), $payload);
            }
            foreach ($webPush->flush() as $report) {
                if ($report->isSubscriptionExpired()) {
                    PushSubscription::where('endpoint', $report->getEndpoint())->delete();
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function client(): WebPush
    {
        return new WebPush(['VAPID' => [
            'subject' => config('services.webpush.subject'),
            'publicKey' => config('services.webpush.public_key'),
            'privateKey' => config('services.webpush.private_key'),
        ]]);
    }

    protected function subscription(PushSubscription $s): Subscription
    {
        return Subscription::create([
            'endpoint' => $s->endpoint,
            'publicKey' => $s->public_key,
            'authToken' => $s->auth_token,
            'contentEncoding' => $s->content_encoding ?: 'aes128gcm',
        ]);
    }
}
