<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Short "New sign-in" notice sent when a sign-in comes from a different IP than the previous one. */
class NewSignInNotification extends Notification
{
    public function __construct(public string $ip, public string $userAgent = '') {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New sign-in to '.config('app.name'))
            ->line("Your account was just signed in from a new address ({$this->ip}).")
            ->when($this->userAgent !== '', fn (MailMessage $m) => $m->line('Device: '.mb_substr($this->userAgent, 0, 140)))
            ->line('If this was you, nothing to do. If not, change your password and remove unknown passkeys under Settings > Security.');
    }
}
