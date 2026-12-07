<?php

namespace App\Http\Middleware\AgentApi;

use App\Models\Agent;
use App\Services\AgentApi\AgentApiException;
use App\Services\AgentApi\AgentContext;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates `Authorization: Bearer` Sanctum tokens whose tokenable is an external Agent.
 * Refuses expired / revoked tokens, removed agents and personal agents whose principal is gone,
 * enforces the token's client limit, and records last use on the token and the agent.
 */
class AuthenticateAgentToken
{
    public const HEADER_CLIENT = 'X-Workspace-Client';

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        if (! $bearer) {
            throw $this->unauthenticated('Missing bearer token.');
        }
        $token = PersonalAccessToken::findToken($bearer);
        if (! $token || $token->tokenable_type !== (new Agent)->getMorphClass()) {
            throw $this->unauthenticated('Invalid token.');
        }
        if (! $token->expires_at) {
            throw $this->unauthenticated('Token has no expiry; issue a new one.', 'token_invalid');
        }
        if ($token->expires_at->isPast()) {
            throw $this->unauthenticated('Token expired.', 'token_expired');
        }

        $agent = Agent::withTrashed()->with(['member', 'principal'])->find($token->tokenable_id);
        if (! $agent || $agent->trashed()) {
            throw $this->unauthenticated('This agent has been removed.', 'agent_removed');
        }
        if (! $agent->isExternal()) {
            throw new AgentApiException(403, 'forbidden', 'Only external agents use the agent API.');
        }
        if ($agent->isPersonal() && (! $agent->principal || $agent->principal->isRemoved())) {
            throw $this->unauthenticated('The person this agent acts for has been removed.', 'principal_removed');
        }

        $client = strtolower((string) $request->header(self::HEADER_CLIENT));
        $client = in_array($client, ['mcp', 'cli'], true) ? $client : null;
        if ($token->client_limit && $token->client_limit !== $client) {
            throw new AgentApiException(403, 'client_not_allowed',
                "This token is limited to the {$token->client_limit} client (send header ".self::HEADER_CLIENT.': '.$token->client_limit.').');
        }

        // Record use without touching updated_at.
        PersonalAccessToken::whereKey($token->id)->update([
            'last_used_at' => now(), 'last_used_ip' => $request->ip(), 'last_used_client' => $client,
        ]);
        $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip(), 'last_used_client' => $client])->syncOriginal();
        Agent::whereKey($agent->id)->update(['last_seen_at' => now()]);
        $agent->last_seen_at = now();
        $agent->syncOriginal();

        app()->instance(AgentContext::class, new AgentContext($agent, $token, $client));
        $request->attributes->set('agent', $agent);

        return $next($request);
    }

    protected function unauthenticated(string $message, string $code = 'unauthenticated'): AgentApiException
    {
        return new AgentApiException(401, $code, $message, [], ['WWW-Authenticate' => 'Bearer']);
    }
}
