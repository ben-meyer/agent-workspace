<?php

namespace App\Commands;

class ThreadCommand extends WsCommand
{
    protected $signature = 'thread {id : Thread id}';

    protected $description = 'Read a thread with all its messages';

    protected function perform(): int
    {
        $r = $this->api()->get('threads/'.rawurlencode($this->argument('id')));
        if ($this->json($r)) {
            return 0;
        }
        $t = $r['thread'] ?? [];
        $this->line('<options=bold>Thread '.($t['id'] ?? '?').'</>'.(! empty($t['paused']) ? ' <fg=yellow>(paused)</>' : ''));
        if (! empty($t['root_message'])) {
            $root = is_array($t['root_message']) ? ($t['root_message']['body'] ?? '') : $t['root_message'];
            $this->line('  '.$this->escape(mb_strimwidth((string) $root, 0, 120, '…')));
        }
        $this->newLine();
        foreach ($r['messages'] ?? [] as $m) {
            $this->printMessage($m);
        }

        return 0;
    }
}
