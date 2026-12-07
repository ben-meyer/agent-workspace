<?php

namespace App\Commands;

class EscalateCommand extends WsCommand
{
    protected $signature = 'escalate {run : Run id} {reason : Why you are escalating}';

    protected $description = 'Escalate to your manager / the invoker';

    protected function perform(): int
    {
        $r = $this->api()->post('escalate', ['run_id' => $this->argument('run'), 'reason' => $this->argument('reason')]);
        if (! $this->json($r)) {
            $this->info('Escalated.');
        }

        return 0;
    }
}
