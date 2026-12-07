<?php

namespace App\Services\NativeAgents;

use App\Models\Agent;
use App\Models\AgentToolPolicy;
use App\Models\AgentWakePermission;
use App\Models\Channel;
use App\Models\KbGrant;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\Member;
use App\Models\User;
use App\Services\Governance\Access;
use App\Services\Governance\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates and updates native agents from the builder form. Least privilege unless the form says otherwise. */
class NativeAgentBuilder
{
    /** @param  array<string, mixed>  $data  validated builder input */
    public function create(User $by, array $data): Agent
    {
        return DB::transaction(function () use ($by, $data) {
            $member = Member::create([
                'kind' => Member::AGENT,
                'handle' => $data['handle'],
                'name' => $data['name'],
                'avatar_color' => $data['avatar_color'] ?? Member::palette(Member::count() + 2),
            ]);
            $agent = Agent::create([
                'member_id' => $member->id,
                'type' => Agent::NATIVE,
                'scope' => Agent::SCOPE_WORKSPACE,
                'status' => 'idle',
                'created_by_user_id' => $by->id,
                'manager_member_id' => $by->member_id,
                'wake_policy' => 'named',
            ]);
            KnowledgeBase::create([
                'name' => $member->name.' memory',
                'slug' => Str::slug($member->name).'-memory-'.$agent->id,
                'description' => 'Private memory for '.$member->name,
                'memory_agent_id' => $agent->id,
                'created_by_member_id' => $member->id,
            ]);
            Audit::record('agent.created', ['actor' => $by, 'subject' => $agent, 'outputs' => ['type' => 'native', 'handle' => $member->handle]]);
            $this->apply($by, $agent, $data);

            return $agent;
        });
    }

    public function update(User $by, Agent $agent, array $data): Agent
    {
        return DB::transaction(function () use ($by, $agent, $data) {
            $agent->member->update(array_filter([
                'name' => $data['name'] ?? null,
                'avatar_color' => $data['avatar_color'] ?? null,
            ]));
            $this->apply($by, $agent, $data);
            Audit::record('agent.updated', ['actor' => $by, 'subject' => $agent, 'outputs' => ['type' => 'native']]);

            return $agent->refresh();
        });
    }

    protected function apply(User $by, Agent $agent, array $data): void
    {
        $agent->update([
            'role' => $data['role'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            'provider' => $data['provider'] ?? 'greenpt',
            'model' => $data['model'] ?? null,
            'manager_member_id' => $data['manager_member_id'] ?? $agent->manager_member_id,
            'wake_policy' => $data['wake_policy'] ?? $agent->wake_policy,
            'monthly_run_limit' => (int) ($data['monthly_run_limit'] ?? $agent->monthly_run_limit),
            'monthly_post_limit' => (int) ($data['monthly_post_limit'] ?? $agent->monthly_post_limit),
            'monthly_cost_limit_micros' => isset($data['monthly_cost_usd']) ? (int) round($data['monthly_cost_usd'] * 1_000_000) : $agent->monthly_cost_limit_micros,
            'per_run_action_limit' => (int) ($data['per_run_action_limit'] ?? $agent->per_run_action_limit),
        ]);
        if (config('workspace_pricing.eu_providers') && ! in_array($agent->provider, config('workspace_pricing.eu_providers'), true)) {
            Audit::record('agent.provider_outside_eu', ['actor' => $by, 'subject' => $agent, 'outputs' => ['provider' => $agent->provider]]);
        }

        $this->syncWake($agent, $data);
        $this->syncChannels($by, $agent, $data['channel_ids'] ?? []);
        if ($by->isOwner() && array_key_exists('kb_grants', $data)) {
            $this->syncKbGrants($by, $agent, $data['kb_grants'] ?? []);
        }
        $this->syncMcp($by, $agent, $data['mcp_server_ids'] ?? [], $data['tool_policies'] ?? []);
    }

    protected function syncWake(Agent $agent, array $data): void
    {
        $agent->wakePermissions()->delete();
        if (($data['wake_policy'] ?? $agent->wake_policy) === 'named') {
            foreach (array_unique($data['wake_member_ids'] ?? []) as $memberId) {
                AgentWakePermission::firstOrCreate(['agent_id' => $agent->id, 'member_id' => $memberId]);
            }
        }
    }

    protected function syncChannels(User $by, Agent $agent, array $channelIds): void
    {
        $byMember = $by->ensureMember();
        $allowed = Channel::query()->whereIn('id', $channelIds)->where('kind', Channel::KIND_CHANNEL)->get()
            ->filter(fn (Channel $c) => Access::canSeeChannel($byMember, $c))->pluck('id')->all();
        $current = $agent->member->channels()->where('kind', Channel::KIND_CHANNEL)->pluck('channels.id')->all();
        foreach (array_diff($current, $allowed) as $id) {
            $agent->member->channels()->detach($id);
        }
        foreach (array_diff($allowed, $current) as $id) {
            $agent->member->channels()->attach($id, ['added_by_member_id' => $byMember->id]);
        }
        if ($current !== [] || $allowed !== []) {
            Audit::record('agent.channels_set', ['actor' => $by, 'subject' => $agent, 'outputs' => ['channel_ids' => $allowed]]);
        }
    }

    /** @param  list<array{kb_id: int, access: string}>  $grants */
    protected function syncKbGrants(User $by, Agent $agent, array $grants): void
    {
        $keep = [];
        foreach ($grants as $g) {
            $kb = KnowledgeBase::find($g['kb_id']);
            if (! $kb || $kb->isMemory()) {
                continue;
            }
            $access = $g['access'] === 'write' ? 'write' : 'read';
            $grant = KbGrant::updateOrCreate(
                ['knowledge_base_id' => $kb->id, 'member_id' => $agent->member_id],
                ['access' => $access, 'granted_by_user_id' => $by->id],
            );
            if ($grant->wasRecentlyCreated || $grant->wasChanged('access')) {
                Audit::record('kb.grant_set', ['actor' => $by, 'subject' => $kb, 'outputs' => ['member_id' => $agent->member_id, 'access' => $access]]);
            }
            $keep[] = $kb->id;
        }
        $removed = KbGrant::where('member_id', $agent->member_id)->whereNotIn('knowledge_base_id', $keep)
            ->whereHas('knowledgeBase', fn ($q) => $q->whereNull('memory_agent_id'))->get();
        foreach ($removed as $grant) {
            Audit::record('kb.grant_removed', ['actor' => $by, 'subject' => $grant->knowledgeBase, 'outputs' => ['member_id' => $agent->member_id]]);
            $grant->delete();
        }
    }

    /**
     * @param  list<int>  $serverIds
     * @param  array<int|string, string>  $policies  mcp_server_tool_id => allow|ask|deny
     */
    protected function syncMcp(User $by, Agent $agent, array $serverIds, array $policies): void
    {
        $servers = McpServer::query()->whereIn('id', $serverIds)->with('tools')->get();
        $agent->mcpServers()->sync($servers->pluck('id')->all());
        $toolIds = $servers->flatMap->tools->pluck('id')->all();
        AgentToolPolicy::where('agent_id', $agent->id)->whereNotIn('mcp_server_tool_id', $toolIds)->delete();

        foreach ($servers->flatMap->tools as $tool) {
            $existing = AgentToolPolicy::where('agent_id', $agent->id)->where('mcp_server_tool_id', $tool->id)->first();
            $wanted = $policies[$tool->id] ?? $existing?->policy ?? ToolKind::suggestedPolicy($tool->name, $tool->description, $tool->review_status);
            if (! in_array($wanted, [AgentToolPolicy::ALLOW, AgentToolPolicy::ASK, AgentToolPolicy::DENY], true)) {
                $wanted = AgentToolPolicy::DENY;
            }
            // Nothing unreviewed is ever stored as usable.
            if ($tool->review_status !== 'reviewed') {
                $wanted = AgentToolPolicy::DENY;
            }
            if (! $existing || $existing->policy !== $wanted) {
                AgentToolPolicy::updateOrCreate(['agent_id' => $agent->id, 'mcp_server_tool_id' => $tool->id], ['policy' => $wanted]);
                Audit::record('agent.tool_policy_set', ['actor' => $by, 'subject' => $agent, 'outputs' => ['tool' => $tool->name, 'server' => $tool->mcp_server_id, 'policy' => $wanted]]);
            }
        }
    }
}
