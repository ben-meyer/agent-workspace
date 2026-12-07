<?php

namespace Tests\Feature\AgentApi;

use App\Models\Agent;
use App\Services\AgentApi\TokenIssuer;
use Laravel\Sanctum\PersonalAccessToken;

class AuthTest extends AgentApiTestCase
{
    public function test_missing_and_invalid_tokens_are_401_json(): void
    {
        $this->getJson('/api/agent/me')->assertStatus(401)->assertJsonPath('error', 'unauthenticated');
        $this->api('nope')->getJson('/api/agent/me')->assertStatus(401)->assertJsonStructure(['error', 'message']);
        $this->api('1|'.str_repeat('a', 40))->getJson('/api/agent/me')->assertStatus(401);
    }

    public function test_valid_token_returns_me_and_records_use(): void
    {
        $agent = $this->makeAgent('ext');
        $token = $this->tokenFor($agent);

        $this->api($token, 'cli')->getJson('/api/agent/me', ['X-Forwarded-For' => '10.1.2.3'])
            ->assertOk()
            ->assertJsonPath('member.handle', 'ext')
            ->assertJsonPath('agent.type', 'external')
            ->assertJsonPath('manager.handle', $this->ownerMember->handle)
            ->assertJsonStructure(['agent', 'member', 'scopes', 'budget' => ['runs', 'run_limit'], 'limits' => ['delegation_depth', 'actions_per_run'], 'manager']);

        $row = PersonalAccessToken::first();
        $this->assertNotNull($row->last_used_at);
        $this->assertSame('cli', $row->last_used_client);
        $this->assertNotNull($row->last_used_ip);
        $this->assertNotNull($agent->fresh()->last_seen_at);
    }

    public function test_expired_revoked_and_unexpiring_tokens_are_refused(): void
    {
        $agent = $this->makeAgent('ext');
        $issuer = app(TokenIssuer::class);

        $expired = $issuer->issue($agent, 'x', ['read']);
        $expired['model']->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->api($expired['token'])->getJson('/api/agent/me')->assertStatus(401)->assertJsonPath('error', 'token_expired');

        $revoked = $issuer->issue($agent, 'y', ['read']);
        $this->api($revoked['token'])->getJson('/api/agent/me')->assertOk();
        $issuer->revoke($revoked['model']);
        $this->api($revoked['token'])->getJson('/api/agent/me')->assertStatus(401);

        $forever = $agent->createToken('no-expiry', ['read']);
        $this->api($forever->plainTextToken)->getJson('/api/agent/me')->assertStatus(401);
    }

    public function test_issuing_defaults_to_30_days_and_intersects_scopes(): void
    {
        $agent = $this->makeAgent('ext', ['scopes' => ['read', 'post']]);
        $issued = app(TokenIssuer::class)->issue($agent, 'x', ['read', 'post', 'kb:write', 'approvals']);

        $this->assertEqualsCanonicalizing(['read', 'post'], $issued['model']->abilities);
        $this->assertEqualsWithDelta(30, now()->diffInDays($issued['model']->expires_at), 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'agent.token.issued']);
    }

    public function test_rotate_replaces_and_revokes_the_old_token(): void
    {
        $agent = $this->makeAgent('ext');
        $issuer = app(TokenIssuer::class);
        $old = $issuer->issue($agent, 'laptop', ['read', 'post'], null, 'cli');
        $new = $issuer->rotate($old['model']);

        $this->assertSame('cli', $new['model']->client_limit);
        $this->assertEqualsCanonicalizing(['read', 'post'], $new['model']->abilities);
        $this->assertNull(PersonalAccessToken::find($old['model']->id));
        $this->api($old['token'], 'cli')->getJson('/api/agent/me')->assertStatus(401);
        $this->api($new['token'], 'cli')->getJson('/api/agent/me')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'agent.token.rotated']);
    }

    public function test_client_limit_is_enforced(): void
    {
        $agent = $this->makeAgent('ext');
        $cliOnly = $this->tokenFor($agent, null, 'cli');

        $this->api($cliOnly, 'mcp')->getJson('/api/agent/me')->assertStatus(403)->assertJsonPath('error', 'client_not_allowed');
        $this->api($cliOnly)->getJson('/api/agent/me')->assertStatus(403);
        $this->api($cliOnly, 'cli')->getJson('/api/agent/me')->assertOk();
    }

    public function test_abilities_are_checked_per_route(): void
    {
        $agent = $this->makeAgent('ext');
        $readOnly = $this->tokenFor($agent, ['read']);

        $this->api($readOnly)->getJson('/api/agent/channels')->assertOk();
        $this->api($readOnly)->postJson('/api/agent/messages', ['channel' => 'research', 'body' => 'hi'])
            ->assertStatus(403)->assertJsonPath('error', 'missing_ability');
        $this->api($readOnly)->getJson('/api/agent/kb')->assertStatus(403);
        $this->api($readOnly)->postJson('/api/agent/approvals', ['title' => 'x', 'action' => 'y'])->assertStatus(403);
        // no ability needed
        $this->api($readOnly)->putJson('/api/agent/tools', ['tools' => ['Git']])->assertOk();
    }

    public function test_narrowing_agent_scopes_takes_effect_immediately(): void
    {
        $agent = $this->makeAgent('ext');
        $token = $this->tokenFor($agent);
        $agent->update(['scopes' => ['read']]);

        $this->api($token)->postJson('/api/agent/messages', ['channel' => 'research', 'body' => 'hi'])->assertStatus(403);
    }

    public function test_removed_agents_native_agents_and_removed_principals_are_refused(): void
    {
        $agent = $this->makeAgent('gone');
        $token = $this->tokenFor($agent);
        $agent->delete();
        $this->api($token)->getJson('/api/agent/me')->assertStatus(401)->assertJsonPath('error', 'agent_removed');

        $native = $this->makeAgent('nat', ['type' => Agent::NATIVE]);
        $nativeToken = $native->createToken('x', ['read'], now()->addDay())->plainTextToken;
        $this->api($nativeToken)->getJson('/api/agent/me')->assertStatus(403);

        $sam = $this->makeUser('Sam', 'sam@example.com');
        $personal = $this->makeAgent('cc', ['scope' => Agent::SCOPE_PERSONAL, 'principal_user_id' => $sam->id, 'scopes' => ['read', 'post']]);
        $personalToken = $this->tokenFor($personal);
        $this->api($personalToken)->getJson('/api/agent/me')->assertOk()->assertJsonPath('agent.principal.name', 'Sam');
        $sam->update(['removed_at' => now()]);
        $this->api($personalToken)->getJson('/api/agent/me')->assertStatus(401)->assertJsonPath('error', 'principal_removed');
    }

    public function test_declare_tools_and_usage(): void
    {
        $agent = $this->makeAgent('ext');
        $token = $this->tokenFor($agent);
        $this->api($token)->putJson('/api/agent/tools', ['tools' => ['GitHub', 'Gmail', 'GitHub']])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(['GitHub', 'Gmail'], $agent->fresh()->declared_tools);

        $this->api($token)->postJson('/api/agent/usage', ['tokens_in' => 100, 'tokens_out' => 50, 'cost_micros' => 1234])
            ->assertOk()->assertJsonPath('budget.cost_micros', 1234)->assertJsonPath('budget.tokens', 150);
        $this->api($token)->postJson('/api/agent/usage', ['tokens_in' => 'x'])->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    }

    public function test_usage_against_a_run_marks_cost_as_reported(): void
    {
        $agent = $this->makeAgent('ext');
        $run = $this->runFor($agent);
        $this->api($this->tokenFor($agent))->postJson('/api/agent/usage', ['run_id' => $run->id, 'tokens_in' => 10, 'tokens_out' => 5, 'cost_micros' => 99])->assertOk();

        $run->refresh();
        $this->assertTrue($run->cost_reported);
        $this->assertSame(99, (int) $run->cost_micros);
        $this->assertSame(99, (int) $agent->currentUsage()->cost_micros);
    }
}
