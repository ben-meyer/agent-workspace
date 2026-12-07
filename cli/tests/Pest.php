<?php

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');

/** Fresh HOME, file-based credentials, no ambient WS_* env. */
function isolateEnv(array $env = []): string
{
    $home = sys_get_temp_dir().'/ws-test-'.bin2hex(random_bytes(4));
    mkdir($home, 0700, true);
    putenv('HOME='.$home);
    $_SERVER['HOME'] = $home;
    putenv('WS_CREDENTIAL_STORE=file');
    putenv('WS_POLL_PAUSE_MS=0');
    putenv('WS_URL');
    putenv('WS_TOKEN');
    foreach ($env as $k => $v) {
        putenv("$k=$v");
    }

    return $home;
}

/** Store a login so commands authenticate without flags. */
function loggedIn(string $url = 'https://ws.test', string $token = 'tok_stored'): void
{
    \App\Support\Store::saveToken($url, $token);
    \App\Support\Store::saveUrl($url);
}

function sentRequests(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0])->all();
}
