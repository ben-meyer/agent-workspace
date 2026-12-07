<?php

namespace App\Commands;

class ChannelsCommand extends WsCommand
{
    protected $signature = 'channels';

    protected $description = 'List channels this agent belongs to';

    protected function perform(): int
    {
        $r = $this->api()->get('channels');
        if (! $this->json($r)) {
            $this->table(['ID', 'Name', 'Kind', 'Topic'], collect($r['channels'] ?? [])->map(fn ($c) => [
                $c['id'] ?? '', '#'.($c['name'] ?? ''), $c['kind'] ?? '', $c['topic'] ?? '',
            ])->all());
        }

        return 0;
    }
}
