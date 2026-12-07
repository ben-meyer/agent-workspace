<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Channel;
use App\Models\Run;
use App\Models\User;
use App\Services\Governance\BudgetGuard;
use App\Services\Orchestration\LoopGuard;
use Illuminate\Support\Str;

/**
 * Shapes agents for the org chart, profile and connection pages.
 */
class AgentPresenter
{
    /** Compact node used by the org chart. */
    public static function node(Agent $agent, array $pendingByAgent, ?int $viewerManageable = null): array
    {
        $manager = $agent->manager_member_id ? Agent::query()->where('member_id', $agent->manager_member_id)->first() : null;
        $parent = $manager && ! $manager->isPersonal() && ! $agent->isPersonal() ? $manager->member_id : null;

        return [
            'id' => $agent->id,
            'member' => $agent->member->toCard(),
            'type' => $agent->type,
            'scope' => $agent->scope,
            'role' => $agent->role,
            'principal_name' => $agent->principal?->name,
            'status' => $agent->status,
            'paused_reason' => $agent->paused_reason,
            'reachability' => $agent->reachability(),
            'last_seen_at' => $agent->last_seen_at?->toIso8601String(),
            'budget_ratio' => BudgetGuard::ratio($agent),
            'runs' => $agent->currentUsage()->runs,
            'run_limit' => $agent->monthly_run_limit,
            'pending_approvals' => $pendingByAgent[$agent->id] ?? 0,
            'parent_member_id' => $parent,
            'manager_name' => $agent->manager?->name,
            'asks_for_approval' => $agent->asks_for_approval,
            'declared_tools_count' => count($agent->declared_tools ?? []),
        ];
    }

    /** Full profile payload. */
    public static function profile(Agent $agent, User $viewer): array
    {
        $agent->loadMissing(['member', 'principal', 'manager']);
        $meter = BudgetGuard::meter($agent);

        $channels = Channel::query()->forMember($agent->member_id)->where('kind', Channel::KIND_CHANNEL)
            ->whereNull('archived_at')->orderBy('name')->get(['channels.id', 'channels.name']);

        $runs = Run::query()->where('agent_id', $agent->id)->with(['channel:id,name', 'triggerMessage:id,body'])
            ->latest('id')->limit(10)->get()
            ->map(fn (Run $r) => [
                'id' => $r->id,
                'status' => $r->status,
                'excerpt' => Str::limit(trim((string) ($r->brief ?: $r->triggerMessage?->body)), 140),
                'summary' => $r->summary ? Str::limit($r->summary, 160) : null,
                'channel_id' => $r->channel_id,
                'channel_name' => $r->channel?->name,
                'thread_id' => $r->thread_id,
                'duration_seconds' => $r->started_at ? (int) $r->started_at->diffInSeconds($r->finished_at ?? now()) : 0,
                'steps_count' => $r->steps_count,
                'cost_micros' => (int) $r->cost_micros,
                'started_at' => ($r->started_at ?? $r->created_at)?->toIso8601String(),
            ]);

        $grants = $agent->member->kbGrants()->with('knowledgeBase:id,name,slug,memory_agent_id')->get()
            ->filter(fn ($g) => $g->knowledgeBase)
            ->map(fn ($g) => ['kb_id' => $g->knowledge_base_id, 'name' => $g->knowledgeBase->name, 'access' => $g->access])->values();

        $skills = $agent->skillVersions()->with('skill:id,name,slug')->get()
            ->map(fn ($v) => ['id' => $v->id, 'name' => $v->skill?->name, 'slug' => $v->skill?->slug, 'version' => $v->version])->values();

        $reports = Agent::query()->with('member')->where('manager_member_id', $agent->member_id)->get()
            ->map(fn (Agent $a) => ['id' => $a->id, 'member' => $a->member->toCard(), 'role' => $a->role]);

        $pending = Approval::query()->where('agent_id', $agent->id)->where('status', 'pending')
            ->when(! $viewer->isOwner(), fn ($q) => $q->where('approver_user_id', $viewer->id))->count();

        return [
            'id' => $agent->id,
            'member' => $agent->member->toCard(),
            'type' => $agent->type,
            'scope' => $agent->scope,
            'role' => $agent->role,
            'description' => $agent->description,
            'status' => $agent->status,
            'paused_reason' => $agent->paused_reason,
            'consecutive_failures' => $agent->consecutive_failures,
            'reachability' => $agent->reachability(),
            'last_seen_at' => $agent->last_seen_at?->toIso8601String(),
            'client_label' => $agent->client_label,
            'manager' => $agent->manager ? ['member_id' => $agent->manager->id, 'name' => $agent->manager->name, 'agent_id' => $agent->manager->agent?->id] : null,
            'principal' => $agent->principal ? ['id' => $agent->principal->id, 'name' => $agent->principal->name, 'member_id' => $agent->principal->member_id] : null,
            'asks_for_approval' => $agent->asks_for_approval,
            'declared_tools' => $agent->declared_tools ?? [],
            'wake_policy' => $agent->wake_policy,
            'wake_member_ids' => $agent->wakePermissions()->pluck('member_id')->map(fn ($i) => (int) $i)->all(),
            'post_mode' => $agent->post_mode,
            'allowed_channel_ids' => $agent->allowed_channel_ids,
            'scopes' => $agent->scopes ?? [],
            'budget' => $meter,
            'limits' => [
                'monthly_run_limit' => $agent->monthly_run_limit,
                'monthly_post_limit' => $agent->monthly_post_limit,
                'monthly_cost_usd' => round($agent->monthly_cost_limit_micros / 1_000_000, 2),
                'per_run_action_limit' => $agent->per_run_action_limit,
                'posts_per_hour' => $agent->posts_per_hour,
            ],
            'loop_limits' => [
                ['label' => 'Delegation depth', 'value' => LoopGuard::limit('delegation_depth'), 'hint' => 'hand-offs deep from the original request'],
                ['label' => 'Agent turns without a human', 'value' => LoopGuard::limit('agent_turns_without_human'), 'hint' => 'per thread, then it pauses'],
                ['label' => 'Pair exchanges', 'value' => LoopGuard::limit('pair_exchanges'), 'hint' => 'back-and-forth between two agents'],
                ['label' => 'Concurrent runs', 'value' => LoopGuard::limit('concurrent_runs'), 'hint' => 'at the same time'],
                ['label' => 'Actions per run', 'value' => min(LoopGuard::limit('actions_per_run'), max(1, $agent->per_run_action_limit ?: PHP_INT_MAX)), 'hint' => 'posts and tool calls in one run'],
            ],
            'channels' => $channels,
            'kb_grants' => $grants,
            'skills' => $skills,
            'runs' => $runs,
            'reports' => $reports,
            'pending_approvals' => $pending,
            'token_count' => $agent->tokens()->count(),
        ];
    }
}
