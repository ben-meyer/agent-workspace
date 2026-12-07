<?php

namespace App\Http\Requests\Agents;

use App\Models\Agent;
use App\Services\Agents\AgentHierarchy;
use Illuminate\Foundation\Http\FormRequest;

class StoreExternalAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isOwner();
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'handle' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{1,31}$/', 'unique:members,handle'],
            'role' => ['nullable', 'string', 'max:120'],
            'manager_member_id' => ['nullable', 'integer', 'exists:members,id', function ($attribute, $value, $fail) {
                // A brand-new agent has no reports, so only the manager's own rules apply.
                if ($value && (int) $value !== AgentHierarchy::ownerMemberId()) {
                    $manager = Agent::query()->where('member_id', $value)->first();
                    if (! $manager || $manager->isPersonal()) {
                        $fail('A manager is Ben or another workspace agent.');
                    }
                }
            }],
        ];
    }

    public function messages(): array
    {
        return ['handle.regex' => 'Use lowercase letters, numbers, dashes or underscores (2–32 characters).'];
    }
}
