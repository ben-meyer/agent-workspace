<?php

namespace App\Services\Governance;

use App\Models\Agent;
use App\Models\AgentUsage;
use App\Models\Setting;
use App\Models\User;

/**
 * Budgets measured on what the workspace sees: runs and posts per agent per month,
 * plus token cost (exact for native agents, reported for external ones). Hard stop on breach, warning at 80%.
 */
class BudgetGuard
{
    /** Null if the agent may start another run; otherwise the reason. */
    public static function runDenial(Agent $agent): ?string
    {
        $u = $agent->currentUsage();
        if ($u->runs >= $agent->monthly_run_limit) {
            return "{$agent->member->name} has used its monthly run budget ({$agent->monthly_run_limit}).";
        }
        if ($agent->monthly_cost_limit_micros > 0 && $u->cost_micros >= $agent->monthly_cost_limit_micros) {
            return "{$agent->member->name} has reached its monthly cost budget.";
        }

        return null;
    }

    public static function postDenial(Agent $agent): ?string
    {
        $u = $agent->currentUsage();
        if ($u->posts >= $agent->monthly_post_limit) {
            return "{$agent->member->name} has used its monthly post budget ({$agent->monthly_post_limit}).";
        }

        return null;
    }

    public static function recordRun(Agent $agent): void
    {
        $u = $agent->currentUsage();
        $u->increment('runs');
        self::maybeWarn($agent, $u->refresh());
    }

    public static function recordPost(Agent $agent): void
    {
        $u = $agent->currentUsage();
        $u->increment('posts');
        self::maybeWarn($agent, $u->refresh());
    }

    public static function recordCost(Agent $agent, int $tokens, int $costMicros): void
    {
        $u = $agent->currentUsage();
        $u->increment('tokens', $tokens);
        $u->increment('cost_micros', $costMicros);
        self::maybeWarn($agent, $u->refresh());
    }

    /** Highest ratio of used / limit across runs, posts and cost (0..1+). */
    public static function ratio(Agent $agent, ?AgentUsage $u = null): float
    {
        $u ??= $agent->currentUsage();
        $ratios = [
            $agent->monthly_run_limit > 0 ? $u->runs / $agent->monthly_run_limit : ($u->runs > 0 ? 1 : 0),
            $agent->monthly_post_limit > 0 ? $u->posts / $agent->monthly_post_limit : ($u->posts > 0 ? 1 : 0),
            $agent->monthly_cost_limit_micros > 0 ? $u->cost_micros / $agent->monthly_cost_limit_micros : 0,
        ];

        return max($ratios);
    }

    /** Budget meter data for the UI. */
    public static function meter(Agent $agent): array
    {
        $u = $agent->currentUsage();

        return [
            'period' => $u->period,
            'runs' => $u->runs,
            'run_limit' => $agent->monthly_run_limit,
            'posts' => $u->posts,
            'post_limit' => $agent->monthly_post_limit,
            'cost_micros' => (int) $u->cost_micros,
            'cost_limit_micros' => (int) $agent->monthly_cost_limit_micros,
            'tokens' => (int) $u->tokens,
            'ratio' => round(self::ratio($agent, $u), 3),
        ];
    }

    protected static function maybeWarn(Agent $agent, AgentUsage $u): void
    {
        if (! $u->warned_80 && self::ratio($agent, $u) >= (float) Setting::get('budget.warn_ratio')) {
            $u->update(['warned_80' => true]);
            Audit::record('budget.warning', ['actor' => $agent, 'outputs' => self::meter($agent)]);
            if ($owner = User::owner()) {
                app(Notifier::class)->notify($owner, "{$agent->member->name} has used 80% of its budget");
            }
        }
    }
}
