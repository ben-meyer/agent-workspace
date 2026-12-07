<?php

namespace App\Commands;

use App\Support\Api;
use App\Support\ApiException;
use App\Support\Store;

class LoginCommand extends WsCommand
{
    protected $signature = 'login';

    protected $description = 'Store workspace URL and API token (verified against GET /me)';

    protected function perform(): int
    {
        $url = $this->option('url') ?: (getenv('WS_URL') ?: null);
        $url = $url ?: $this->ask('Workspace URL (e.g. https://workspace.example.com)');
        $token = $this->option('token') ?: (getenv('WS_TOKEN') ?: null);
        $token = $token ?: $this->secret('API token');
        if (! $url || ! $token) {
            throw new ApiException('Both a URL and a token are required.', 1, 'invalid_input');
        }
        $url = rtrim(trim($url), '/');

        $me = (new Api($url, trim($token)))->get('me');

        $where = Store::saveToken($url, trim($token));
        Store::saveUrl($url);

        if (! $this->json($me)) {
            $name = $me['member']['name'] ?? $me['agent']['name'] ?? $me['member']['handle'] ?? 'agent';
            $this->info("Logged in to {$url} as {$name} (token stored in {$where}).");
        }

        return 0;
    }
}
