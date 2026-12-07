<?php

namespace App\Services\NativeAgents;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Run;
use App\Models\User;
use App\Services\Governance\ApprovalService;

/** Asks the owner to raise an agent's monthly budget. Applied by the BUDGET_RAISE handler. */
class BudgetRaiser
{
    public const FIELDS = ['monthly_run_limit', 'monthly_post_limit', 'monthly_cost_limit_micros', 'per_run_action_limit'];

    /** @param  array<string, int>  $limits  new values for any of self::FIELDS */
    public function request(Agent $agent, array $limits, ?string $reason, ?Run $run = null, ?User $by = null): ?Approval
    {
        $owner = User::owner();
        if (! $owner) {
            return null;
        }
        $limits = collect($limits)->only(self::FIELDS)->map(fn ($v) => max(0, (int) $v))->all();
        if ($limits === []) {
            return null;
        }
        $already = Approval::where('kind', Approval::BUDGET_RAISE)->where('status', Approval::PENDING)->where('agent_id', $agent->id)->exists();
        if ($already) {
            return null;
        }
        $current = collect($limits)->map(fn ($v, $k) => (int) $agent->{$k})->all();

        return app(ApprovalService::class)->request([
            'kind' => Approval::BUDGET_RAISE,
            'run' => $run,
            'agent_id' => $agent->id,
            'approver' => $owner,
            'requested_by_member_id' => $by?->member_id ?? $agent->member_id,
            'title' => "{$agent->member->name} needs a bigger budget",
            'action_summary' => $this->summary($agent, $current, $limits),
            'reason' => $reason,
            'payload' => ['agent_id' => $agent->id, 'limits' => $limits, 'current' => $current],
        ]);
    }

    protected function summary(Agent $agent, array $current, array $new): string
    {
        $names = [
            'monthly_run_limit' => 'Runs a month',
            'monthly_post_limit' => 'Posts a month',
            'monthly_cost_limit_micros' => 'Cost a month',
            'per_run_action_limit' => 'Actions per run',
        ];
        $fmt = fn (string $k, int $v) => $k === 'monthly_cost_limit_micros' ? '$'.number_format($v / 1_000_000, 2) : (string) $v;
        $lines = collect($new)->map(fn ($v, $k) => "{$names[$k]}: ".$fmt($k, $current[$k] ?? 0).' → '.$fmt($k, $v))->implode("\n");

        return "Raise {$agent->member->name}'s limits:\n{$lines}";
    }
}
