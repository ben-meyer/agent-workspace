<?php

namespace App\Commands;

use App\Support\ApiException;

class KbCommand extends WsCommand
{
    protected $signature = 'kb {action : list|search|read|write|request-access} {args?* : Arguments for the action}
        {--limit=8 : Result limit (search)}
        {--file= : Read body from a file (write)}
        {--body= : Body text (write)}
        {--item= : Existing item id to update (write)}
        {--write : Request write access (request-access)}
        {--reason= : Reason (request-access)}';

    protected $description = 'Knowledge bases: list | search <kb|*> <query> | read <kb> <item> | write <kb> <title> | request-access <kb>';

    protected function perform(): int
    {
        $a = (array) $this->argument('args');

        return match ($this->argument('action')) {
            'list' => $this->list(),
            'search' => $this->search($this->need($a, 2, 'ws kb search <kb|*> <query>')),
            'read' => $this->read($this->need($a, 2, 'ws kb read <kb> <item>')),
            'write' => $this->write($this->need($a, 2, 'ws kb write <kb> <title> [--file=|--body=] [--item=]')),
            'request-access' => $this->requestAccess($this->need($a, 1, 'ws kb request-access <kb> [--write] --reason=...')),
            default => throw new ApiException('Unknown kb action. Use list, search, read, write or request-access.', 1, 'invalid_input'),
        };
    }

    private function need(array $a, int $n, string $usage): array
    {
        if (count($a) < $n) {
            throw new ApiException("Usage: {$usage}", 1, 'invalid_input');
        }

        return $a;
    }

    private function list(): int
    {
        $r = $this->api()->get('kb');
        if (! $this->json($r)) {
            $this->table(['KB', 'Description', 'Size', 'Access'], collect($r['knowledge_bases'] ?? [])->map(fn ($k) => [
                $k['slug'] ?? $k['name'] ?? '', $k['description'] ?? '', $k['size'] ?? '', is_array($k['access'] ?? null) ? implode(',', $k['access']) : ($k['access'] ?? ''),
            ])->all());
        }

        return 0;
    }

    private function search(array $a): int
    {
        $query = ['q' => implode(' ', array_slice($a, 1)), 'limit' => $this->option('limit')];
        if ($a[0] !== '*') {
            $query['kb'] = $a[0];
        }
        $r = $this->api()->get('kb/search', $query);
        if ($this->json($r)) {
            return 0;
        }
        $results = $r['results'] ?? [];
        if (! $results) {
            $this->line('<fg=gray>No results.</>');
        }
        foreach ($results as $x) {
            $this->line('<options=bold>'.$this->escape((string) ($x['title'] ?? '?')).'</> <fg=gray>'.($x['kb'] ?? $x['kb_slug'] ?? '').'/'.($x['id'] ?? $x['item_id'] ?? '').'</> '.$this->untrustedTag());
            $snippet = $x['snippet'] ?? $x['excerpt'] ?? $x['body'] ?? null;
            if ($snippet) {
                $this->line('  '.$this->escape(mb_strimwidth(str_replace("\n", ' ', (string) $snippet), 0, 200, '…')));
            }
        }

        return 0;
    }

    private function read(array $a): int
    {
        $r = $this->api()->get('kb/'.rawurlencode($a[0]).'/items/'.rawurlencode($a[1]));
        if ($this->json($r)) {
            return 0;
        }
        $i = $r['item'] ?? [];
        $this->line('<options=bold>'.$this->escape((string) ($i['title'] ?? '')).'</> '.$this->untrustedTag());
        $this->newLine();
        $this->line($this->escape((string) ($i['body'] ?? $i['content'] ?? '')));

        return 0;
    }

    private function write(array $a): int
    {
        $body = $this->option('body');
        if ($this->option('file')) {
            $path = $this->option('file');
            $body = $path === '-' ? stream_get_contents(STDIN) : (is_file($path) ? file_get_contents($path) : throw new ApiException("File not found: {$path}", 1, 'invalid_input'));
        }
        if ($body === null || $body === '') {
            throw new ApiException('Provide --file= or --body=.', 1, 'invalid_input');
        }
        $payload = ['title' => $a[1], 'body' => $body];
        $base = 'kb/'.rawurlencode($a[0]).'/items';
        $r = $this->option('item')
            ? $this->api()->put($base.'/'.rawurlencode($this->option('item')), $payload)
            : $this->api()->post($base, $payload);
        if (! $this->json($r)) {
            $this->info(($this->option('item') ? 'Updated' : 'Created').' item '.($r['item']['id'] ?? '').'.');
        }

        return 0;
    }

    private function requestAccess(array $a): int
    {
        if (! $this->option('reason')) {
            throw new ApiException('--reason= is required.', 1, 'invalid_input');
        }
        $r = $this->api()->post('kb/'.rawurlencode($a[0]).'/access-requests', [
            'access' => $this->option('write') ? 'write' : 'read',
            'reason' => $this->option('reason'),
        ]);
        if (! $this->json($r)) {
            $this->info('Access request '.($r['approval']['id'] ?? '').' submitted ('.($r['approval']['status'] ?? 'pending').').');
        }

        return 0;
    }
}
