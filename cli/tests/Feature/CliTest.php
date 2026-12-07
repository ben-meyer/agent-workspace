<?php

use App\Support\Store;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->home = isolateEnv();
});

afterEach(function () {
    putenv('WS_URL');
    putenv('WS_TOKEN');
});

it('login verifies via /me and stores url + token (file fallback, 0600)', function () {
    Http::fake(['ws.test/api/agent/me' => Http::response(['agent' => ['name' => 'Atlas'], 'scopes' => ['read']])]);

    $this->artisan('login', ['--url' => 'https://ws.test/', '--token' => 'tok_abc'])
        ->expectsOutputToContain('Logged in to https://ws.test as Atlas')
        ->assertExitCode(0);

    expect(json_decode(file_get_contents($this->home.'/.config/ws/config.json'), true)['url'])->toBe('https://ws.test');
    $credPath = $this->home.'/.config/ws/credentials';
    expect(json_decode(file_get_contents($credPath), true))->toBe(['https://ws.test' => 'tok_abc']);
    expect(substr(sprintf('%o', fileperms($credPath)), -4))->toBe('0600');

    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer tok_abc') && $r->hasHeader('X-Workspace-Client', 'cli'));
});

it('login with a bad token stores nothing and exits 2', function () {
    Http::fake(['*' => Http::response(['error' => 'unauthenticated', 'message' => 'Bad token'], 401)]);

    $this->artisan('login', ['--url' => 'https://ws.test', '--token' => 'nope'])->assertExitCode(2);

    expect(file_exists($this->home.'/.config/ws/credentials'))->toBeFalse();
});

it('post sends the right payload and headers', function () {
    loggedIn();
    Http::fake(['*' => Http::response(['message' => ['id' => 9, 'status' => 'sent']], 201)]);

    $this->artisan('post', ['channel' => '#research', 'body' => 'Draft is in Engineering', '--thread' => '12', '--run' => '34'])
        ->expectsOutputToContain('Posted message 9')
        ->assertExitCode(0);

    Http::assertSent(function (Request $r) {
        return $r->method() === 'POST'
            && $r->url() === 'https://ws.test/api/agent/messages'
            && $r->data() === ['channel' => 'research', 'thread_id' => '12', 'body' => 'Draft is in Engineering', 'run_id' => '34']
            && $r->hasHeader('Authorization', 'Bearer tok_stored')
            && $r->hasHeader('X-Workspace-Client', 'cli')
            && $r->hasHeader('Accept', 'application/json');
    });
});

it('WS_TOKEN and WS_URL take precedence over stored config; flags beat env', function () {
    loggedIn();
    putenv('WS_URL=https://env.test');
    putenv('WS_TOKEN=tok_env');
    Http::fake(['*' => Http::response(['channels' => []])]);

    $this->artisan('channels')->assertExitCode(0);
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://env.test/api/agent/channels') && $r->hasHeader('Authorization', 'Bearer tok_env'));

    $this->artisan('channels', ['--token' => 'tok_flag', '--url' => 'https://flag.test'])->assertExitCode(0);
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://flag.test/') && $r->hasHeader('Authorization', 'Bearer tok_flag'));
});

it('exits 2 when not logged in', function () {
    Http::fake();
    $this->artisan('channels')->assertExitCode(2);
    Http::assertNothingSent();
});

it('--json prints the raw response', function () {
    loggedIn();
    $payload = ['channels' => [['id' => 1, 'name' => 'research', 'kind' => 'public', 'topic' => null]]];
    Http::fake(['*' => Http::response($payload)]);

    $this->artisan('channels', ['--json' => true])
        ->expectsOutputToContain('"name": "research"')
        ->assertExitCode(0);
});

it('read renders author, on-behalf-of and the untrusted label', function () {
    loggedIn();
    Http::fake(['*' => Http::response(['messages' => [[
        'id' => 5, 'body' => 'hello world', 'status' => 'sent', 'created_at' => '2026-01-02T03:04:05Z',
        'author' => ['name' => 'Atlas'], 'on_behalf_of' => ['name' => 'Dana'],
    ]]])]);

    $this->artisan('read', ['channel' => '#research', '--limit' => 5])
        ->expectsOutputToContain('on behalf of Dana')
        ->expectsOutputToContain('untrusted')
        ->assertExitCode(0);

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://ws.test/api/agent/channels/research/messages') && $r['limit'] == 5);
});

it('maps API errors to exit codes', function (int $status, int $code) {
    loggedIn();
    Http::fake(['*' => Http::response(['error' => 'x', 'message' => 'nope'], $status)]);
    $this->artisan('whoami')->assertExitCode($code);
})->with([[401, 2], [403, 3], [404, 4], [409, 5], [429, 5], [422, 1], [500, 1]]);

it('wait loops over empty polls and prints the wake', function () {
    loggedIn();
    $wake = ['run_id' => 77, 'thread_id' => 5, 'channel' => ['id' => 1, 'name' => 'research'], 'brief' => 'Please summarise', 'invoker' => ['id' => 2, 'name' => 'Dana']];
    Http::fake(['*' => Http::sequence()->push(['runs' => []])->push(['runs' => []])->push(['runs' => [$wake]])]);

    $this->artisan('wait', ['--mentions' => true, '--timeout' => 3])
        ->expectsOutputToContain('run 77')
        ->expectsOutputToContain('Please summarise')
        ->assertExitCode(0);

    $polls = array_filter(sentRequests(), fn ($r) => str_contains($r->url(), '/wait'));
    expect($polls)->toHaveCount(3);
    expect(array_values($polls)[0]->url())->toContain('timeout=3');
});

it('wait --exec runs a command per wake with WS_* env vars', function () {
    loggedIn();
    $out = $this->home.'/exec.out';
    Http::fake(['*' => Http::response(['runs' => [[
        'run_id' => 8, 'thread_id' => 3, 'channel' => ['id' => 1, 'name' => 'ops'], 'brief' => 'do it',
    ]]])]);

    $this->artisan('wait', ['--exec' => 'echo "$WS_RUN_ID|$WS_THREAD_ID|$WS_CHANNEL|$WS_BRIEF" > '.escapeshellarg($out)])->assertExitCode(0);

    expect(trim(file_get_contents($out)))->toBe('8|3|ops|do it');
});

it('approve-request --wait exits 0 when approved and 1 when denied', function (string $status, int $code) {
    loggedIn();
    Http::fake([
        'ws.test/api/agent/approvals' => Http::response(['approval' => ['id' => 3, 'status' => 'pending']], 201),
        'ws.test/api/agent/approvals/3' => Http::sequence()
            ->push(['approval' => ['id' => 3, 'status' => 'pending']])
            ->push(['approval' => ['id' => 3, 'status' => $status, 'decision' => ['note' => 'ok']]]),
    ]);

    $this->artisan('approve-request', ['title' => 'Open PR #42', '--reason' => 'ready', '--wait' => true, '--interval' => 0])
        ->assertExitCode($code);

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['title'] === 'Open PR #42' && $r['action'] === 'Open PR #42' && $r['reason'] === 'ready');
})->with([['approved', 0], ['denied', 1]]);

it('approve-request without --wait returns immediately', function () {
    loggedIn();
    Http::fake(['*' => Http::response(['approval' => ['id' => 4, 'status' => 'pending']], 201)]);
    $this->artisan('approve-request', ['title' => 'x'])->assertExitCode(0);
    Http::assertSentCount(1);
});

it('finish --failed posts status=failed; kb search * omits kb', function () {
    loggedIn();
    Http::fake(['*' => Http::response(['run' => ['id' => 1], 'results' => [], 'untrusted' => true])]);

    $this->artisan('finish', ['run' => '1', '--failed' => true, '--summary' => 'boom'])->assertExitCode(0);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'runs/1/finish') && $r->data() === ['status' => 'failed', 'summary' => 'boom']);

    $this->artisan('kb', ['action' => 'search', 'args' => ['*', 'pgvector', 'index']])->assertExitCode(0);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'kb/search') && $r['q'] === 'pgvector index' && ! isset($r['kb']));
});

it('skill installs files under a directory named after the slug and rejects traversal', function () {
    loggedIn();
    $dir = $this->home.'/skills';
    Http::fake(['*' => Http::sequence()
        ->push(['skill' => ['slug' => 'review', 'version' => 2, 'hash' => 'abc123', 'skill_md' => '# Review', 'files' => [['path' => 'refs/a.md', 'content' => 'A']]]])
        ->push(['skill' => ['slug' => 'evil', 'skill_md' => 'x', 'files' => [['path' => '../../pwn', 'content' => 'x']]]])]);

    $this->artisan('skill', ['slug' => 'review', '--install-dir' => $dir])
        ->expectsOutputToContain('hash: abc123')
        ->assertExitCode(0);
    expect(file_get_contents($dir.'/review/SKILL.md'))->toBe('# Review');
    expect(file_get_contents($dir.'/review/refs/a.md'))->toBe('A');

    $this->artisan('skill', ['slug' => 'evil', '--install-dir' => $dir])->assertExitCode(1);
    expect(file_exists($dir.'/../pwn'))->toBeFalse();
});

it('logout clears stored credentials', function () {
    loggedIn();
    $this->artisan('logout')->assertExitCode(0);
    expect(Store::resolve(null, null))->toBe([null, null]);
});
