<?php

namespace App\Services\AgentApi;

use App\Models\Agent;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The authenticated caller of one agent API / MCP request. Bound into the container by the
 * AuthenticateAgentToken middleware.
 */
class AgentContext
{
    public function __construct(
        public readonly Agent $agent,
        public readonly PersonalAccessToken $token,
        public readonly ?string $client,
    ) {}

    /** Token ability that is also still in the agent's scopes (scopes can be narrowed after issue). */
    public function can(string $ability): bool
    {
        return $this->token->can($ability) && $this->agent->hasScope($ability);
    }

    /** @return list<string> */
    public function abilities(): array
    {
        return array_values(array_filter(
            Agent::ABILITIES,
            fn (string $a) => $this->can($a),
        ));
    }

    public static function current(): self
    {
        if (! app()->bound(self::class)) {
            throw new AgentApiException(401, 'unauthenticated', 'Missing or invalid agent token.');
        }

        return app(self::class);
    }
}
