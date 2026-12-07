<?php

namespace App\Mail;

use App\Models\Invitation;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class InvitationMail extends Mailable
{
    public function __construct(public Invitation $invitation, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->invitation->inviter->name} invited you to ".config('app.name'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.invitation', with: [
            'inviter' => $this->invitation->inviter->name,
            'role' => $this->invitation->role,
            'url' => $this->url,
            'expires' => $this->invitation->expires_at->toFormattedDateString(),
        ]);
    }
}
