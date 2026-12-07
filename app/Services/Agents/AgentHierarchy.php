<?php

namespace App\Services\Agents;

use App\Events\AgentStatusChanged;
use App\Models\Agent;
use App\Models\Member;
use App\Models\User;
use App\Services\Governance\Audit;

/**
 * The org chart rules: one manager per agent (Ben or another workspace agent), no cycles,
 * personal agents stay with their principal.
 */
class AgentHierarchy
{
    public static function ownerMemberId(): ?int
    {
        return User::owner()?->member_id;
    }

    /** Null when $managerMemberId is a valid manager for $agent, otherwise the reason it is not. */
    public static function managerError(Agent $agent, ?int $managerMemberId): ?string
    {
        if ($agent->isPersonal()) {
            return 'A personal agent stays with the person who connected it.';
        }
        if ($managerMemberId === null || $managerMemberId === self::ownerMemberId()) {
            return null;
        }
        if ($managerMemberId === $agent->member_id) {
            return 'An agent cannot manage itself.';
        }
        $manager = Agent::query()->where('member_id', $managerMemberId)->first();
        if (! $manager) {
            return 'A manager is Ben or another agent.';
        }
        if ($manager->isPersonal()) {
            return "Personal agents can't manage other agents.";
        }
        // Walk up the chain: the agent must not appear among its new manager's ancestors.
        $seen = [];
        $cursor = $manager;
        while ($cursor && ! in_array($cursor->id, $seen, true)) {
            if ($cursor->member_id === $agent->member_id) {
                return "{$manager->member->name} already reports to {$agent->member->name}, so this would create a loop.";
            }
            $seen[] = $cursor->id;
            $cursor = $cursor->manager_member_id
                ? Agent::query()->where('member_id', $cursor->manager_member_id)->first()
                : null;
        }

        return null;
    }

    public static function reassign(Agent $agent, ?int $managerMemberId, User $by): void
    {
        $before = $agent->manager_member_id;
        $managerMemberId ??= self::ownerMemberId();
        $agent->update(['manager_member_id' => $managerMemberId]);
        Audit::record('agent.reassigned', [
            'actor' => $by,
            'subject' => $agent,
            'inputs' => ['manager_member_id' => $before],
            'outputs' => ['manager_member_id' => $managerMemberId],
        ]);
    }

    /** Circuit breaker reset. */
    public static function resume(Agent $agent, User $by): void
    {
        $agent->update(['status' => 'idle', 'consecutive_failures' => 0, 'paused_reason' => null]);
        Audit::record('agent.resumed', ['actor' => $by, 'subject' => $agent]);
        AgentStatusChanged::dispatch($agent);
    }

    /** Member ids of agents that are valid managers (workspace agents, not personal ones). */
    public static function managerOptions(?Agent $except = null): array
    {
        $owner = User::owner()?->member;
        $options = [];
        if ($owner) {
            $options[] = ['member_id' => $owner->id, 'name' => $owner->name, 'kind' => 'human'];
        }
        Agent::query()->with('member')->where('scope', Agent::SCOPE_WORKSPACE)
            ->when($except, fn ($q) => $q->where('id', '!=', $except->id))
            ->get()
            ->filter(fn (Agent $a) => ! $except || self::managerError($except, $a->member_id) === null)
            ->each(function (Agent $a) use (&$options) {
                $options[] = ['member_id' => $a->member_id, 'name' => $a->member->name, 'kind' => 'agent'];
            });

        return $options;
    }

    /** Humans who can be named as people allowed to wake an agent. */
    public static function humanOptions(): array
    {
        return User::query()->whereNull('removed_at')->whereNotNull('member_id')->with('member')->get()
            ->map(fn (User $u) => ['member_id' => $u->member_id, 'name' => $u->name, 'role' => $u->role, 'initials' => $u->member->initials(), 'avatar_color' => $u->member->avatar_color])
            ->values()->all();
    }

    public static function memberFor(Agent $agent): Member
    {
        return $agent->member;
    }
}
