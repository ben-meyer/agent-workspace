<?php

namespace App\Http\Requests\Agents;

use App\Models\Agent;
use App\Models\Channel;
use App\Services\Agents\AgentHierarchy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // checked in the controller (owner, or principal for a personal agent's wake settings)
    }

    public function rules(): array
    {
        /** @var Agent $agent */
        $agent = $this->route('agent');
        $policies = $agent->isPersonal() ? ['principal', 'named'] : ['channel', 'named'];

        return [
            'role' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'manager_member_id' => ['sometimes', 'nullable', 'integer', 'exists:members,id', function ($attribute, $value, $fail) use ($agent) {
                if ($error = AgentHierarchy::managerError($agent, $value ? (int) $value : null)) {
                    $fail($error);
                }
            }],
            'wake_policy' => ['sometimes', Rule::in($policies)],
            'wake_member_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'wake_member_ids.*' => ['integer', 'exists:members,id'],
            'post_mode' => ['sometimes', Rule::in(['direct', 'draft'])],
            'monthly_run_limit' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'monthly_post_limit' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'monthly_cost_usd' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'per_run_action_limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'channel_ids' => ['sometimes', 'nullable', 'array'],
            'channel_ids.*' => ['integer', Rule::exists('channels', 'id')->where('kind', Channel::KIND_CHANNEL)],
            'scopes' => ['sometimes', 'array'],
            'scopes.*' => ['string', Rule::in(Agent::ABILITIES)],
        ];
    }
}
