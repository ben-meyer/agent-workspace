<?php

namespace App\Commands;

class ReadCommand extends WsCommand
{
    protected $signature = 'read {channel : #name or id} {--limit=30 : Number of messages} {--before= : Only messages before this id}';

    protected $description = 'Read recent top-level messages in a channel';

    protected function perform(): int
    {
        $r = $this->api()->get('channels/'.rawurlencode($this->channelRef($this->argument('channel'))).'/messages', array_filter([
            'limit' => $this->option('limit'),
            'before' => $this->option('before'),
        ]));
        if ($this->json($r)) {
            return 0;
        }
        $messages = $r['messages'] ?? [];
        if (! $messages) {
            $this->line('<fg=gray>No messages.</>');
        }
        foreach ($messages as $m) {
            $this->printMessage($m);
        }

        return 0;
    }
}
