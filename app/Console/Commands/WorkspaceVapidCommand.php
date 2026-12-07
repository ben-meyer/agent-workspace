<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class WorkspaceVapidCommand extends Command
{
    protected $signature = 'workspace:vapid';

    protected $description = 'Generate VAPID keys for Web Push and print the .env lines';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $this->line('Add these to your .env:');
        $this->newLine();
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->line('VAPID_SUBJECT="mailto:'.config('mail.from.address').'"');

        return self::SUCCESS;
    }
}
