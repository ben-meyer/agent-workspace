<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\User;
use App\Services\Governance\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Applies owner (or principal) edits to an agent and records before/after in the audit log.
 */
class AgentConfigurator
{
    public const OWNER_FIELDS = [
        'role', 'description', 'manager_member_id', 'wake_policy', 'wake_member_ids',
        'monthly_run_limit', 'monthly_post_limit', 'monthly_cost_usd', 'per_run_action_limit',
        'channel_ids', 'scopes',
    ];

    /** What a personal agent's principal may change on their own agent. */
    public const PRINCIPAL_FIELDS = ['wake_policy', 'wake_member_ids', 'post_mode'];

    public function update(Agent $agent, array $data, User $by): Agent
    {
        return DB::transaction(function () use ($agent, $data, $by) {
            $before = [];
            $after = [];
            $set = function (string $key, mixed $value) use ($agent, &$before, &$after) {
                $old = $agent->getAttribute($key);
                if ($old !== $value && $old != $value) {
                    $before[$key] = $old;
                    $after[$key] = $value;
                    $agent->setAttribute($key, $value);
                }
            };

            foreach (['role', 'description', 'wake_policy', 'post_mode', 'monthly_run_limit', 'monthly_post_limit', 'per_run_action_limit'] as $key) {
                if (array_key_exists($key, $data)) {
                    $set($key, $data[$key]);
                }
            }
            if (array_key_exists('monthly_cost_usd', $data)) {
                $set('monthly_cost_limit_micros', (int) round(((float) $data['monthly_cost_usd']) * 1_000_000));
            }
            if (array_key_exists('scopes', $data)) {
                $scopes = array_values(array_intersect(Agent::ABILITIES, $data['scopes'] ?? []));
                $set('scopes', $scopes);
            }
            if (array_key_exists('manager_member_id', $data)) {
                $set('manager_member_id', $data['manager_member_id'] ?: AgentHierarchy::ownerMemberId());
            }
            $agent->save();

            if (array_key_exists('wake_member_ids', $data)) {
                $wanted = collect($data['wake_member_ids'] ?? [])->map(fn ($id) => (int) $id)
                    ->reject(fn ($id) => $id === $agent->member_id)->unique()->values();
                $current = $agent->wakePermissions()->pluck('member_id')->map(fn ($i) => (int) $i);
                if ($wanted->sort()->values()->all() !== $current->sort()->values()->all()) {
                    $before['wake_member_ids'] = $current->all();
                    $after['wake_member_ids'] = $wanted->all();
                    $agent->wakePermissions()->whereNotIn('member_id', $wanted->all())->delete();
                    foreach ($wanted->diff($current) as $memberId) {
                        $agent->wakePermissions()->create(['member_id' => $memberId]);
                    }
                }
            }

            if (array_key_exists('channel_ids', $data)) {
                $wanted = collect($data['channel_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
                $current = Channel::query()->forMember($agent->member_id)->where('kind', Channel::KIND_CHANNEL)->pluck('id')->map(fn ($i) => (int) $i);
                if ($wanted->sort()->values()->all() !== $current->sort()->values()->all()) {
                    $before['channel_ids'] = $current->all();
                    $after['channel_ids'] = $wanted->all();
                    foreach ($current->diff($wanted) as $id) {
                        Channel::find($id)?->members()->detach($agent->member_id);
                    }
                    foreach ($wanted->diff($current) as $id) {
                        Channel::find($id)?->members()->syncWithoutDetaching([$agent->member_id => ['added_by_member_id' => $by->member_id]]);
                    }
                }
            }

            if ($after) {
                Audit::record('agent.updated', ['actor' => $by, 'subject' => $agent, 'inputs' => $before, 'outputs' => $after]);
            }

            return $agent;
        });
    }
}
