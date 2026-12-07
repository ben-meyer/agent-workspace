<?php

namespace App\Commands;

use App\Support\Store;

class LogoutCommand extends WsCommand
{
    protected $signature = 'logout';

    protected $description = 'Remove the stored token and URL';

    protected function perform(): int
    {
        [$url] = Store::resolve($this->option('url'), null);
        if ($url) {
            Store::deleteToken($url);
        }
        Store::clearUrl();
        $this->info('Logged out.');

        return 0;
    }
}
