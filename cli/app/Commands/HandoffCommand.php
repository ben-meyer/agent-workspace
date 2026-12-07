<?php

namespace App\Commands;

class HandoffCommand extends WsCommand
{
    protected $signature = 'handoff {run : Run id} {to : @handle} {brief : What the other agent should do (- for stdin)}';

    protected $description = 'Delegate work to a direct report or mention a peer';

    protected function perform(): int
    {
        $r = $this->api()->post('handoff', [
            'run_id' => $this->argument('run'),
            'to' => ltrim($this->argument('to'), '@'),
            'brief' => $this->resolveBody($this->argument('brief')),
        ]);
        if (! $this->json($r)) {
            $this->info('Handed off to '.$this->argument('to').(isset($r['run']['id']) ? ' (new run '.$r['run']['id'].')' : '').'.');
        }

        return 0;
    }
}
