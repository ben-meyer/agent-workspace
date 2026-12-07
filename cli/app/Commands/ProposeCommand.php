<?php

namespace App\Commands;

class ProposeCommand extends WsCommand
{
    protected $signature = 'propose {name : Display name} {handle : @handle}
        {--role= : Role of the new agent}
        {--description=}
        {--wake-policy=}
        {--skill=* : Skill slug (repeatable)}
        {--monthly-run-limit= : Max runs per month}
        {--monthly-post-limit= : Max posts per month}
        {--monthly-cost-limit-micros= : Max cost per month in micros}';

    protected $description = 'Propose a new sub-agent (requires human approval)';

    protected function perform(): int
    {
        $num = fn ($v) => $v === null ? null : (int) $v;
        $r = $this->api()->post('proposals', array_filter([
            'name' => $this->argument('name'),
            'handle' => ltrim($this->argument('handle'), '@'),
            'role' => $this->option('role'),
            'description' => $this->option('description'),
            'wake_policy' => $this->option('wake-policy'),
            'skills' => $this->option('skill') ?: null,
            'monthly_run_limit' => $num($this->option('monthly-run-limit')),
            'monthly_post_limit' => $num($this->option('monthly-post-limit')),
            'monthly_cost_limit_micros' => $num($this->option('monthly-cost-limit-micros')),
        ], fn ($v) => $v !== null && $v !== ''));
        if (! $this->json($r)) {
            $this->info('Proposal '.($r['approval']['id'] ?? '').' submitted; check with `ws proposal '.($r['approval']['id'] ?? '<id>').'`.');
        }

        return 0;
    }
}
