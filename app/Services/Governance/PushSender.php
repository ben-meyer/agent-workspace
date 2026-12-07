<?php

namespace App\Services\Governance;

use App\Models\User;

interface PushSender
{
    /** Send a content-free push ("1 approval waiting") to all of a user's subscriptions. */
    public function send(User $user, string $title): void;
}
