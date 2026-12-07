<?php

namespace App\Http\Requests\Agents;

use App\Models\Agent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IssueTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // checked in the controller
    }

    public function rules(): array
    {
        /** @var Agent $agent */
        $agent = $this->route('agent');

        return [
            'name' => ['required', 'string', 'max:80'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in($agent->scopes ?? [])],
            // Expiry is required: tokens never live forever.
            'expires_in_days' => ['required', 'integer', 'min:1', 'max:365'],
            'client_limit' => ['nullable', Rule::in(['mcp', 'cli'])],
        ];
    }

    public function messages(): array
    {
        return ['abilities.*.in' => 'A token can only hold abilities this agent has been given.'];
    }
}
