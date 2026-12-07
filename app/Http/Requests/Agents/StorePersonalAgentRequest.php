<?php

namespace App\Http\Requests\Agents;

use App\Models\Channel;
use App\Models\Member;
use App\Services\Governance\Access;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePersonalAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ! $this->user()->isRemoved();
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'handle' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{1,31}$/', 'unique:members,handle'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(['read', 'post'])],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', function ($attribute, $value, $fail) {
                $member = $this->user()->ensureMember();
                $channel = Channel::find($value);
                if (! $channel || $channel->kind !== Channel::KIND_CHANNEL || ! Access::canSeeChannel($member, $channel)) {
                    $fail('You can only limit your agent to channels you can see.');
                }
            }],
            'post_mode' => ['required', Rule::in(['direct', 'draft'])],
            'wake_policy' => ['required', Rule::in(['principal', 'named'])],
            'wake_member_ids' => ['nullable', 'array', 'max:50'],
            'wake_member_ids.*' => ['integer', Rule::exists('members', 'id')->where('kind', Member::HUMAN)],
        ];
    }

    public function messages(): array
    {
        return ['handle.regex' => 'Use lowercase letters, numbers, dashes or underscores (2–32 characters).'];
    }
}
