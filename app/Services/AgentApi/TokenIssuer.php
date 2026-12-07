<?php

namespace App\Services\AgentApi;

use App\Models\Agent;
use App\Services\Governance\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Issues, rotates and revokes the Sanctum personal access tokens of external agents.
 * Abilities are always the intersection of what is requested and the agent's scopes; an expiry
 * is always set (default 30 days); the plain token is returned once and stored hashed.
 */
class TokenIssuer
{
    public const CLIENTS = ['mcp', 'cli'];

    /**
     * @param  list<string>  $abilities
     * @return array{token: string, model: PersonalAccessToken}
     */
    public function issue(Agent $agent, string $name, array $abilities, ?CarbonInterface $expiresAt = null, ?string $clientLimit = null): array
    {
        if ($clientLimit !== null && ! in_array($clientLimit, self::CLIENTS, true)) {
            throw new InvalidArgumentException('Client limit must be "mcp", "cli" or null.');
        }
        $expiresAt ??= now()->addDays((int) config('workspace.agent_api.token_ttl_days', 30));
        if ($expiresAt->isPast()) {
            throw new InvalidArgumentException('Token expiry must be in the future.');
        }
        $granted = array_values(array_intersect(Agent::ABILITIES, $abilities, $agent->scopes ?? []));

        $new = $agent->createToken($name, $granted, $expiresAt);
        /** @var PersonalAccessToken $model */
        $model = $new->accessToken;
        $model->forceFill(['client_limit' => $clientLimit])->save();

        Audit::record('agent.token.issued', [
            'subject' => $model,
            'inputs' => [
                'agent_id' => $agent->id, 'name' => $name, 'abilities' => $granted,
                'expires_at' => $expiresAt->toIso8601String(), 'client_limit' => $clientLimit,
            ],
        ]);

        return ['token' => $new->plainTextToken, 'model' => $model];
    }

    /**
     * Issue a replacement with the same name, abilities and client limit, then revoke the old token.
     *
     * @return array{token: string, model: PersonalAccessToken}
     */
    public function rotate(PersonalAccessToken $old, ?CarbonInterface $expiresAt = null): array
    {
        $agent = $old->tokenable;
        if (! $agent instanceof Agent) {
            throw new InvalidArgumentException('Only agent tokens can be rotated.');
        }

        return DB::transaction(function () use ($old, $agent, $expiresAt) {
            $new = $this->issue($agent, $old->name, $old->abilities ?? [], $expiresAt, $old->client_limit);
            $old->delete();
            Audit::record('agent.token.rotated', [
                'subject' => $new['model'],
                'inputs' => ['agent_id' => $agent->id, 'revoked_token_id' => $old->id],
            ]);

            return $new;
        });
    }

    public function revoke(PersonalAccessToken $token): void
    {
        $agentId = $token->tokenable_id;
        $token->delete();
        Audit::record('agent.token.revoked', [
            'subject' => $token,
            'inputs' => ['agent_id' => $agentId, 'token_id' => $token->id, 'name' => $token->name],
        ]);
    }
}
