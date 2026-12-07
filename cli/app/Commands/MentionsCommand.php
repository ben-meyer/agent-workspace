<?php

namespace App\Commands;

class MentionsCommand extends WsCommand
{
    protected $signature = 'mentions';

    protected $description = 'List pending wakes without blocking';

    protected function perform(): int
    {
        $r = $this->api()->get('mentions');
        if ($this->json($r)) {
            return 0;
        }
        $runs = $r['runs'] ?? [];
        if (! $runs) {
            $this->line('<fg=gray>Nothing pending.</>');
        }
        foreach ($runs as $w) {
            $this->printWake($w);
        }

        return 0;
    }
}
