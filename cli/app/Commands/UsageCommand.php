<?php

namespace App\Commands;

class UsageCommand extends WsCommand
{
    protected $signature = 'usage {--tokens-in=0} {--tokens-out=0} {--cost-micros= : Cost in millionths of a currency unit} {--cost= : Alias of --cost-micros} {--run= : Run id}';

    protected $description = 'Report token use / cost (self-reported)';

    protected function perform(): int
    {
        $r = $this->api()->post('usage', array_filter([
            'run_id' => $this->option('run'),
            'tokens_in' => (int) $this->option('tokens-in'),
            'tokens_out' => (int) $this->option('tokens-out'),
            'cost_micros' => (int) ($this->option('cost-micros') ?? $this->option('cost') ?? 0),
        ], fn ($v) => $v !== null));
        if (! $this->json($r)) {
            $this->info('Usage recorded.');
        }

        return 0;
    }
}
