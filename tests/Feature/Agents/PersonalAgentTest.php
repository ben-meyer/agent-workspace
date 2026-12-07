<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\Member;
use Inertia\Testing\AssertableInertia as Assert;

class PersonalAgentTest extends AgentsTestCase
{
    protected function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Claude Code on MacBook', 'handle' => 'claude-sam', 'scopes' => ['read', 'post'],
            'post_mode' => 'direct', 'wake_policy' => 'principal',
        ];
    }

    public function test_any_human_can_open_the_page_and_connect_a_personal_agent(): void
    {
        $this->actingAs($this->member)->get('/settings/personal-agents')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('settings/personal-agents')->has('agents', 0));

        $research = $this->channel('research', [$this->member, $this->owner]);
        $this->channel('secret', [$this->owner], 'private');

        $response = $this->actingAs($this->member)->post('/settings/personal-agents', $this->payload());

        $agent = Agent::whereHas('member', fn ($q) => $q->where('handle', 'claude-sam'))->firstOrFail();
        $response->assertRedirect("/agents/{$agent->id}/connection");
        $this->assertTrue($agent->isExternal());
        $this->assertTrue($agent->isPersonal());
        $this->assertSame($this->member->id, $agent->principal_user_id);
        $this->assertSame($this->member->member_id, $agent->manager_member_id);
        $this->assertSame(300, $agent->monthly_run_limit);
        $this->assertSame(300, $agent->monthly_post_limit);
        $this->assertSame(30, $agent->posts_per_hour);
        $this->assertSame('principal', $agent->wake_policy);
        $this->assertNull($agent->allowed_channel_ids);
        $this->assertSame(Member::AGENT, $agent->member->kind);

        // No channel limit: joins the channels the principal is in, never ones they are not in.
        $this->assertTrue($research->hasMember($agent->member_id));
        $this->assertFalse(Channel::where('name', 'secret')->first()->hasMember($agent->member_id));
    }

    public function test_channel_limit_caps_where_the_agent_is_added(): void
    {
        $a = $this->channel('research', [$this->member]);
        $b = $this->channel('product', [$this->member]);

        $this->actingAs($this->member)->post('/settings/personal-agents', $this->payload(['channel_ids' => [$a->id]]))->assertSessionHasNoErrors();

        $agent = Agent::whereHas('member', fn ($q) => $q->where('handle', 'claude-sam'))->firstOrFail();
        $this->assertSame([$a->id], $agent->allowed_channel_ids);
        $this->assertTrue($a->hasMember($agent->member_id));
        $this->assertFalse($b->hasMember($agent->member_id));
    }

    public function test_a_channel_the_person_cannot_see_is_rejected(): void
    {
        $private = $this->channel('secret', [$this->owner], 'private');

        $this->actingAs($this->member)->post('/settings/personal-agents', $this->payload(['channel_ids' => [$private->id]]))
            ->assertSessionHasErrors('channel_ids.0');
        $this->assertSame(0, Agent::count());

        // Guests can connect too, but are limited to their channels.
        $this->actingAs($this->guest)->post('/settings/personal-agents', $this->payload(['handle' => 'gus-agent', 'channel_ids' => [$private->id]]))
            ->assertSessionHasErrors('channel_ids.0');
    }

    public function test_read_is_always_granted_and_scopes_are_limited(): void
    {
        $this->actingAs($this->member)->post('/settings/personal-agents', $this->payload(['scopes' => ['post']]))->assertSessionHasNoErrors();
        $agent = Agent::first();
        $this->assertSame(['read', 'post'], $agent->scopes);

        $this->actingAs($this->member)->post('/settings/personal-agents', $this->payload(['handle' => 'other', 'scopes' => ['read', 'kb:write']]))
            ->assertSessionHasErrors('scopes.1');
    }

    public function test_named_wake_people_are_stored_and_handles_are_unique(): void
    {
        $this->actingAs($this->member)->post('/settings/personal-agents', $this->payload([
            'wake_policy' => 'named', 'wake_member_ids' => [$this->owner->member_id], 'post_mode' => 'draft',
        ]))->assertSessionHasNoErrors();

        $agent = Agent::first();
        $this->assertSame('draft', $agent->post_mode);
        $this->assertSame([$this->owner->member_id], $agent->wakePermissions()->pluck('member_id')->all());

        $this->actingAs($this->member)->post('/settings/personal-agents', $this->payload())->assertSessionHasErrors('handle');
    }

    public function test_listing_shows_only_my_agents_and_i_can_revoke_and_delete(): void
    {
        $mine = $this->personalAgent($this->member, 'claude-sam');
        $this->personalAgent($this->owner, 'claude-ben');
        $mine->createToken('laptop', ['read'], now()->addDays(3));

        $this->actingAs($this->member)->get('/settings/personal-agents')->assertInertia(fn (Assert $p) => $p
            ->has('agents', 1)->where('agents.0.id', $mine->id)->where('agents.0.tokens', 1));

        $this->actingAs($this->member)->post("/agents/{$mine->id}/revoke-tokens");
        $this->assertSame(0, $mine->tokens()->count());

        $this->actingAs($this->member)->delete("/agents/{$mine->id}")->assertRedirect('/settings/personal-agents');
        $this->assertNull(Agent::find($mine->id));
    }

    public function test_another_member_cannot_remove_my_personal_agent(): void
    {
        $mine = $this->personalAgent($this->member, 'claude-sam');
        $other = $this->human('Other', 'member');

        $this->actingAs($other)->delete("/agents/{$mine->id}")->assertForbidden();
        $this->actingAs($other)->post("/agents/{$mine->id}/revoke-tokens")->assertForbidden();
        $this->assertNotNull(Agent::find($mine->id));
    }
}
