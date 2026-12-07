<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\Member;
use App\Models\User;
use App\Services\AgentApi\TokenIssuer;
use App\Services\Governance\Access;
use App\Services\Governance\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Creates external agents: workspace ones registered by the owner and personal ones connected by any human.
 */
class AgentRegistrar
{
    public function createWorkspaceExternal(User $owner, array $data): Agent
    {
        return DB::transaction(function () use ($owner, $data) {
            $member = Member::create([
                'kind' => Member::AGENT,
                'handle' => $data['handle'],
                'name' => $data['name'],
                'avatar_color' => Member::palette(Member::count() + 3),
            ]);
            $agent = Agent::create([
                'member_id' => $member->id,
                'type' => Agent::EXTERNAL,
                'scope' => Agent::SCOPE_WORKSPACE,
                'manager_member_id' => $data['manager_member_id'] ?? $owner->member_id,
                'role' => $data['role'] ?? null,
                'status' => 'idle',
                'wake_policy' => 'named',
                'scopes' => Agent::ABILITIES,
                'monthly_run_limit' => 200,
                'monthly_post_limit' => 500,
                'monthly_cost_limit_micros' => 10_000_000,
                'per_run_action_limit' => 50,
                'created_by_user_id' => $owner->id,
            ]);
            Audit::record('agent.created', [
                'actor' => $owner, 'subject' => $agent,
                'outputs' => ['type' => 'external', 'scope' => 'workspace', 'handle' => $member->handle],
            ]);

            return $agent;
        });
    }

    /**
     * @param  array{name: string, handle: string, scopes: array, channel_ids?: array|null, post_mode: string, wake_policy: string, wake_member_ids?: array}  $data
     */
    public function createPersonal(User $principal, array $data): Agent
    {
        return DB::transaction(function () use ($principal, $data) {
            $principalMember = $principal->ensureMember();
            $scopes = array_values(array_unique(array_merge(['read'], $data['scopes'] ?? [])));
            $limit = collect($data['channel_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();

            $member = Member::create([
                'kind' => Member::AGENT,
                'handle' => $data['handle'],
                'name' => $data['name'],
                'avatar_color' => Member::palette(Member::count() + 5),
            ]);
            $agent = Agent::create([
                'member_id' => $member->id,
                'type' => Agent::EXTERNAL,
                'scope' => Agent::SCOPE_PERSONAL,
                'principal_user_id' => $principal->id,
                'manager_member_id' => $principalMember->id,
                'role' => 'Personal agent',
                'client_label' => $data['name'],
                'status' => 'idle',
                'wake_policy' => $data['wake_policy'],
                'post_mode' => $data['post_mode'],
                'allowed_channel_ids' => $limit ?: null,
                'scopes' => $scopes,
                'monthly_run_limit' => 300,
                'monthly_post_limit' => 300,
                'monthly_cost_limit_micros' => 0,
                'posts_per_hour' => 30,
                'per_run_action_limit' => 50,
                'created_by_user_id' => $principal->id,
            ]);

            if ($data['wake_policy'] === 'named') {
                foreach (array_unique($data['wake_member_ids'] ?? []) as $memberId) {
                    if ((int) $memberId !== $principalMember->id) {
                        $agent->wakePermissions()->create(['member_id' => $memberId]);
                    }
                }
            }

            // Least privilege: only the allowed channels, or every channel the principal is in when no limit is set.
            $channels = $limit
                ? Channel::query()->whereIn('id', $limit)->get()
                : Channel::query()->forMember($principalMember)->where('kind', Channel::KIND_CHANNEL)->whereNull('archived_at')->get();
            foreach ($channels as $channel) {
                if ($channel->kind === Channel::KIND_CHANNEL && Access::canSeeChannel($principalMember, $channel)) {
                    $channel->members()->syncWithoutDetaching([$member->id => ['added_by_member_id' => $principalMember->id]]);
                }
            }

            Audit::record('agent.created', [
                'actor' => $principal, 'subject' => $agent,
                'outputs' => ['type' => 'external', 'scope' => 'personal', 'handle' => $member->handle, 'channels' => $channels->pluck('id')->all()],
            ]);

            return $agent;
        });
    }

    /** Removes a personal / external agent: tokens revoked, memberships removed, agent soft-deleted. */
    public function remove(Agent $agent, User $by, TokenIssuer $tokens): void
    {
        DB::transaction(function () use ($agent, $by, $tokens) {
            foreach ($agent->tokens as $token) {
                $tokens->revoke($token);
            }
            DB::table('channel_members')->where('member_id', $agent->member_id)->delete();
            Agent::query()->where('manager_member_id', $agent->member_id)
                ->update(['manager_member_id' => AgentHierarchy::ownerMemberId()]);
            Audit::record('agent.deleted', ['actor' => $by, 'subject' => $agent, 'inputs' => ['handle' => $agent->member->handle]]);
            $agent->delete();
        });
    }
}
