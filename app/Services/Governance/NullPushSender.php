<?php

namespace App\Services\Governance;

use App\Models\User;

class NullPushSender implements PushSender
{
    public function send(User $user, string $title): void {}
}
