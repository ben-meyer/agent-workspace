<?php

namespace App\Http\Requests\Native;

use App\Models\Agent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveNativeAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user || $user->isGuest()) {
            return false;
        }
        $agent = $this->route('agent');
        if ($agent instanceof Agent) {
            return $agent->isNative() && ($user->isOwner() || ($user->canBuildAgents() && $agent->created_by_user_id === $user->id));
        }

        return $user->isOwner() || $user->canBuildAgents();
    }

    public function rules(): array
    {
        $agent = $this->route('agent');
        $creating = ! ($agent instanceof Agent);

        return [
            'name' => ['required', 'string', 'max:80'],
            'handle' => array_values(array_filter([
                $creating ? 'required' : 'prohibited',
                'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_\-]*$/',
                $creating ? Rule::unique('members', 'handle') : null,
            ])),
            'avatar_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'role' => ['nullable', 'string', 'max:120'],
            'instructions' => ['nullable', 'string', 'max:20000'],
            'provider' => ['required', 'string', Rule::in(config('workspace_pricing.selectable_providers'))],
            'model' => ['nullable', 'string', 'max:128'],
            'manager_member_id' => ['nullable', 'integer', 'exists:members,id'],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', 'exists:channels,id'],
            'wake_policy' => ['required', Rule::in(['channel', 'named'])],
            'wake_member_ids' => ['nullable', 'array'],
            'wake_member_ids.*' => ['integer', 'exists:members,id'],
            'kb_grants' => ['nullable', 'array'],
            'kb_grants.*.kb_id' => ['required', 'integer', 'exists:knowledge_bases,id'],
            'kb_grants.*.access' => ['required', Rule::in(['read', 'write'])],
            'monthly_run_limit' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'monthly_post_limit' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'monthly_cost_usd' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'per_run_action_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'mcp_server_ids' => ['nullable', 'array'],
            'mcp_server_ids.*' => ['integer', 'exists:mcp_servers,id'],
            'tool_policies' => ['nullable', 'array'],
            'tool_policies.*' => [Rule::in(['allow', 'ask', 'deny'])],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            $manager = $this->input('manager_member_id');
            if ($manager) {
                $member = \App\Models\Member::find($manager);
                $ok = $member && ($member->isAgent() || $member->user?->isOwner());
                if (! $ok) {
                    $v->errors()->add('manager_member_id', 'A native agent reports to the owner or to another agent.');
                }
                $agent = $this->route('agent');
                if ($agent instanceof Agent && $member && $member->id === $agent->member_id) {
                    $v->errors()->add('manager_member_id', 'An agent cannot manage itself.');
                }
            }
            if (! $this->user()->isOwner() && $this->filled('kb_grants')) {
                $v->errors()->add('kb_grants', 'Only the owner can grant knowledge base access.');
            }
        });
    }
}
