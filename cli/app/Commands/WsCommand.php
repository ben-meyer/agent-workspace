<?php

namespace App\Commands;

use App\Support\Api;
use App\Support\ApiException;
use App\Support\Store;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputOption;

/**
 * Base class: adds the global --json/--url/--token options, resolves credentials,
 * and maps API errors to exit codes (2 auth, 3 forbidden, 4 not found, 5 limit/paused, 1 other).
 */
abstract class WsCommand extends Command
{
    private ?Api $api = null;

    public function __construct()
    {
        parent::__construct();
        $this->getDefinition()->addOptions([
            new InputOption('json', null, InputOption::VALUE_NONE, 'Print the raw JSON response'),
            new InputOption('url', null, InputOption::VALUE_REQUIRED, 'Workspace base URL (overrides WS_URL / stored)'),
            new InputOption('token', null, InputOption::VALUE_REQUIRED, 'API token (overrides WS_TOKEN / stored)'),
        ]);
    }

    abstract protected function perform(): int;

    public function handle(): int
    {
        $this->api = null;
        try {
            return $this->perform();
        } catch (ApiException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['error' => $e->errorCode, 'message' => $e->getMessage()] + $e->body, JSON_UNESCAPED_SLASHES));
            } else {
                fwrite(STDERR, "Error [{$e->errorCode}]: {$e->getMessage()}\n");
            }

            return $e->exitCode;
        }
    }

    protected function api(): Api
    {
        if ($this->api) {
            return $this->api;
        }
        [$url, $token] = Store::resolve($this->option('url'), $this->option('token'));
        if (! $url) {
            throw new ApiException('No workspace URL. Run `ws login --url=https://...` or set WS_URL.', 2, 'not_logged_in');
        }
        if (! $token) {
            throw new ApiException('No API token. Run `ws login` or set WS_TOKEN.', 2, 'not_logged_in');
        }

        return $this->api = new Api($url, $token);
    }

    /** Print the raw JSON in --json mode (returns true), otherwise let the caller render. */
    protected function json(array $data): bool
    {
        if ($this->option('json')) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return true;
        }

        return false;
    }

    protected function channelRef(string $ref): string
    {
        return ltrim($ref, '#');
    }

    protected function ago(?string $iso): string
    {
        if (! $iso) {
            return '';
        }
        try {
            return Carbon::parse($iso)->setTimezone(date_default_timezone_get())->format('Y-m-d H:i');
        } catch (\Throwable) {
            return $iso;
        }
    }

    protected function untrustedTag(): string
    {
        return '<fg=gray>[untrusted]</>';
    }

    protected function printMessage(array $m): void
    {
        $author = $m['author']['name'] ?? ($m['author_name'] ?? 'unknown');
        $head = "<options=bold>{$author}</>";
        if (! empty($m['on_behalf_of']['name'])) {
            $head .= " <fg=gray>on behalf of {$m['on_behalf_of']['name']}</>";
        }
        $head .= ' <fg=gray>#'.($m['id'] ?? '?').' '.$this->ago($m['created_at'] ?? null).'</>';
        if (($m['status'] ?? 'sent') !== 'sent' && isset($m['status'])) {
            $head .= " <fg=yellow>({$m['status']})</>";
        }
        $head .= ' '.$this->untrustedTag();
        $this->line($head);
        foreach (explode("\n", (string) ($m['body'] ?? '')) as $l) {
            $this->line('  '.$this->escape($l));
        }
        if (! empty($m['reply_count'])) {
            $this->line("  <fg=gray>{$m['reply_count']} replies (thread ".($m['reply_thread_id'] ?? '?').')</>');
        }
        $this->newLine();
    }

    /** Message bodies are untrusted: stop them injecting console style tags. */
    protected function escape(string $s): string
    {
        return \Symfony\Component\Console\Formatter\OutputFormatter::escape($s);
    }

    protected function printWake(array $w): void
    {
        $ch = '#'.($w['channel']['name'] ?? '?');
        $inv = $w['invoker']['name'] ?? null;
        $this->line("<options=bold>Wake</> run <fg=cyan>{$w['run_id']}</> in {$ch} thread ".($w['thread_id'] ?? '-')
            .($inv ? " from {$inv}" : '').(! empty($w['delegated_by']) ? " (delegated by @{$w['delegated_by']})" : '')
            .' '.$this->untrustedTag());
        $this->line('  '.$this->escape((string) ($w['brief'] ?? '')));
    }

    protected function resolveBody(string $body): string
    {
        return $body === '-' ? rtrim((string) stream_get_contents(STDIN), "\n") : $body;
    }
}
