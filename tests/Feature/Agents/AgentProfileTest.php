<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\User;
use App\Services\Governance\Access;
use Inertia\Testing\AssertableInertia as Assert;

class AgentProfileTest extends AgentsTestCase
{
    public function test_profile_is_visible_to_members_but_not_guests(): void
    {
        $orion = $this->agent('orion', ['declared_tools' => ['Gmail']]);

        $this->actingAs($this->guest)->get("/agents/{$orion->id}")->assertForbidden();
        $this->actingAs($this->member)->get("/agents/{$orion->id}")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('agents/show')
            ->where('agent.declared_tools', ['Gmail'])
            ->where('can.manage', false)
            ->where('can.connection', false));
        $this->actingAs($this->owner)->get("/agents/{$orion->id}")->assertInertia(fn (Assert $p) => $p
            ->where('can.manage', true)->where('can.connection', true));
    }

    public function test_wake_permission_updates_persist_and_are_enforced(): void
    {
        $channel = $this->channel('research', [$this->owner, $this->member]);
        $orion = $this->agent('orion', ['wake_policy' => 'named']);

        $this->assertNotNull(Access::wakeDenial($this->member->member, $orion, $channel));

        $this->actingAs($this->owner)->patch("/agents/{$orion->id}", [
            'wake_policy' => 'named', 'wake_member_ids' => [$this->member->member_id],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$this->member->member_id], $orion->wakePermissions()->pluck('member_id')->all());
        $this->assertNull(Access::wakeDenial($this->member->member, $orion->fresh(), $channel));
        $this->assertNotNull(Access::wakeDenial($this->guest->member, $orion->fresh(), $channel));

        // Removing the person takes the permission away again.
        $this->actingAs($this->owner)->patch("/agents/{$orion->id}", ['wake_policy' => 'named', 'wake_member_ids' => []]);
        $this->assertNotNull(Access::wakeDenial($this->member->member, $orion->fresh(), $channel));

        // "Anyone in the channel" lets channel members wake it.
        $channel->members()->attach($orion->member_id);
        $this->actingAs($this->owner)->patch("/agents/{$orion->id}", ['wake_policy' => 'channel']);
        $this->assertNull(Access::wakeDenial($this->member->member, $orion->fresh(), $channel));

        $this->assertGreaterThanOrEqual(2, AuditLog::where('action', 'agent.updated')->count());
    }

    public function test_invalid_wake_policy_for_agent_scope_is_rejected(): void
    {
        $orion = $this->agent('orion');
        $this->actingAs($this->owner)->patch("/agents/{$orion->id}", ['wake_policy' => 'principal'])->assertSessionHasErrors('wake_policy');
    }

    public function test_only_owner_can_change_budgets_and_the_change_is_audited_with_before_and_after(): void
    {
        $orion = $this->agent('orion', ['monthly_run_limit' => 100]);

        $this->actingAs($this->member)->patch("/agents/{$orion->id}", ['monthly_run_limit' => 5000])->assertForbidden();

        $this->actingAs($this->owner)->patch("/agents/{$orion->id}", [
            'monthly_run_limit' => 250, 'monthly_post_limit' => 400, 'monthly_cost_usd' => 12.5, 'per_run_action_limit' => 20,
            'role' => 'Chief of staff', 'scopes' => ['read', 'post'],
        ])->assertSessionHasNoErrors();

        $fresh = $orion->fresh();
        $this->assertSame(250, $fresh->monthly_run_limit);
        $this->assertSame(12_500_000, (int) $fresh->monthly_cost_limit_micros);
        $this->assertSame(20, $fresh->per_run_action_limit);
        $this->assertSame(['read', 'post'], $fresh->scopes);

        $log = AuditLog::where('action', 'agent.updated')->latest('id')->first();
        $this->assertSame(100, $log->inputs['monthly_run_limit']);
        $this->assertSame(250, $log->outputs['monthly_run_limit']);
    }

    public function test_owner_manages_channel_membership(): void
    {
        $a = $this->channel('research', [$this->owner]);
        $b = $this->channel('product', [$this->owner]);
        $orion = $this->agent('orion');
        $a->members()->attach($orion->member_id);

        $this->actingAs($this->owner)->patch("/agents/{$orion->id}", ['channel_ids' => [$b->id]])->assertSessionHasNoErrors();

        $this->assertFalse($a->hasMember($orion->member_id));
        $this->assertTrue($b->hasMember($orion->member_id));
    }

    public function test_principal_can_edit_wake_policy_of_their_personal_agent_but_not_budgets(): void
    {
        $personal = $this->personalAgent($this->member, 'claude-sam');

        $this->actingAs($this->member)->patch("/agents/{$personal->id}", [
            'wake_policy' => 'named', 'wake_member_ids' => [$this->owner->member_id], 'monthly_run_limit' => 99999,
        ])->assertSessionHasNoErrors();

        $fresh = $personal->fresh();
        $this->assertSame('named', $fresh->wake_policy);
        $this->assertSame(100, $fresh->monthly_run_limit);
        $this->assertTrue($fresh->wakePermissions()->where('member_id', $this->owner->member_id)->exists());

        $other = $this->human('Other', User::MEMBER);
        $this->actingAs($other)->patch("/agents/{$personal->id}", ['wake_policy' => 'principal'])->assertForbidden();
    }

    public function test_owner_can_revoke_a_personal_agents_tokens_and_remove_it(): void
    {
        $personal = $this->personalAgent($this->member, 'claude-sam');
        $channel = $this->channel('research', [$this->member, $personal]);
        $personal->createToken('laptop', ['read'], now()->addDays(5));

        $this->actingAs($this->owner)->post("/agents/{$personal->id}/revoke-tokens")->assertSessionHasNoErrors();
        $this->assertSame(0, $personal->tokens()->count());

        $this->actingAs($this->owner)->delete("/agents/{$personal->id}")->assertRedirect();
        $this->assertNull(Agent::find($personal->id));
        $this->assertFalse(Channel::find($channel->id)->hasMember($personal->member_id));
    }
}
