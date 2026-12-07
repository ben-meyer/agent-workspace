<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;

class ConnectionTest extends AgentsTestCase
{
    protected function issue(Agent $agent, array $overrides = [])
    {
        return $this->actingAs($this->owner)->post("/agents/{$agent->id}/tokens", $overrides + [
            'name' => 'Pi', 'abilities' => ['read', 'post'], 'expires_in_days' => 30,
        ]);
    }

    public function test_issuing_a_token_returns_the_plain_token_once_and_stores_only_a_hash(): void
    {
        $scout = $this->agent('scout');

        $response = $this->issue($scout, ['client_limit' => 'mcp']);
        $response->assertSessionHasNoErrors();

        $plain = session('issued_token.token');
        $this->assertNotEmpty($plain);
        [, $secret] = explode('|', $plain, 2);

        $row = DB::table('personal_access_tokens')->where('tokenable_id', $scout->id)->first();
        $this->assertSame(hash('sha256', $secret), $row->token);
        $this->assertStringNotContainsString($secret, json_encode($row));
        $this->assertSame('mcp', $row->client_limit);
        $this->assertNotNull($row->expires_at);

        // The connection page shows it on the very next load only.
        $this->get("/agents/{$scout->id}/connection")->assertInertia(fn (Assert $p) => $p
            ->component('agents/connection')
            ->where('issued.token', $plain)
            ->has('tokens', 1)
            ->missing('tokens.0.token'));
        $this->get("/agents/{$scout->id}/connection")->assertInertia(fn (Assert $p) => $p->where('issued', null));
    }

    public function test_expiry_is_required_and_capped(): void
    {
        $scout = $this->agent('scout');

        $this->issue($scout, ['expires_in_days' => null])->assertSessionHasErrors('expires_in_days');
        $this->actingAs($this->owner)->post("/agents/{$scout->id}/tokens", ['name' => 'x', 'abilities' => ['read']])->assertSessionHasErrors('expires_in_days');
        $this->issue($scout, ['expires_in_days' => 366])->assertSessionHasErrors('expires_in_days');
        $this->issue($scout, ['expires_in_days' => 0])->assertSessionHasErrors('expires_in_days');
        $this->assertSame(0, $scout->tokens()->count());

        $this->issue($scout, ['expires_in_days' => 365])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(now()->addDays(365)->timestamp, $scout->tokens()->first()->expires_at->timestamp, 5);
    }

    public function test_abilities_must_be_a_subset_of_the_agents_scopes(): void
    {
        $personal = $this->personalAgent($this->member, 'claude-sam'); // read, post
        $this->actingAs($this->member)->post("/agents/{$personal->id}/tokens", [
            'name' => 'laptop', 'abilities' => ['read', 'kb:write'], 'expires_in_days' => 30,
        ])->assertSessionHasErrors('abilities.1');
        $this->assertSame(0, $personal->tokens()->count());

        $this->actingAs($this->member)->post("/agents/{$personal->id}/tokens", [
            'name' => 'laptop', 'abilities' => ['read'], 'expires_in_days' => 30,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['read'], $personal->tokens()->first()->abilities);
    }

    public function test_rotate_revokes_the_old_token_and_returns_a_new_one(): void
    {
        $scout = $this->agent('scout');
        $this->issue($scout);
        $old = $scout->tokens()->first();

        $this->actingAs($this->owner)->post("/agents/{$scout->id}/tokens/{$old->id}/rotate")->assertSessionHasNoErrors();

        $this->assertNull(PersonalAccessToken::find($old->id));
        $this->assertSame(1, $scout->tokens()->count());
        $new = $scout->tokens()->first();
        $this->assertSame($old->name, $new->name);
        $this->assertNotSame($old->id, $new->id);
        $this->assertNotEmpty(session('issued_token.token'));
        $this->assertSame('rotated', session('issued_token.kind'));
    }

    public function test_revoke_deletes_the_token_and_is_audited(): void
    {
        $scout = $this->agent('scout');
        $this->issue($scout);
        $token = $scout->tokens()->first();

        $this->actingAs($this->owner)->delete("/agents/{$scout->id}/tokens/{$token->id}")->assertSessionHasNoErrors();

        $this->assertSame(0, $scout->tokens()->count());
        $this->assertSame(1, AuditLog::where('action', 'agent.token.revoked')->count());
    }

    public function test_a_token_of_another_agent_cannot_be_revoked_through_this_one(): void
    {
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas');
        $this->issue($atlas);
        $token = $atlas->tokens()->first();

        $this->actingAs($this->owner)->delete("/agents/{$scout->id}/tokens/{$token->id}")->assertNotFound();
        $this->assertSame(1, $atlas->tokens()->count());
    }

    public function test_workspace_agent_connection_is_owner_only(): void
    {
        $scout = $this->agent('scout');

        $this->actingAs($this->member)->get("/agents/{$scout->id}/connection")->assertForbidden();
        $this->actingAs($this->guest)->get("/agents/{$scout->id}/connection")->assertForbidden();
        $this->actingAs($this->member)->post("/agents/{$scout->id}/tokens", ['name' => 'x', 'abilities' => ['read'], 'expires_in_days' => 30])->assertForbidden();
        $this->actingAs($this->owner)->get("/agents/{$scout->id}/connection")->assertOk();
    }

    public function test_personal_agent_connection_is_principal_only(): void
    {
        $personal = $this->personalAgent($this->member, 'claude-sam');

        $this->actingAs($this->member)->get("/agents/{$personal->id}/connection")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('agents/connection'));
        $this->actingAs($this->owner)->get("/agents/{$personal->id}/connection")->assertForbidden();
        $this->actingAs($this->owner)->post("/agents/{$personal->id}/tokens", ['name' => 'x', 'abilities' => ['read'], 'expires_in_days' => 30])->assertForbidden();
    }

    public function test_native_agents_have_no_connection_page(): void
    {
        $native = $this->agent('nat', ['type' => 'native']);
        $this->actingAs($this->owner)->get("/agents/{$native->id}/connection")->assertNotFound();
    }
}
