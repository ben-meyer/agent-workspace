<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AuditLog;
use Inertia\Testing\AssertableInertia as Assert;

class OrgChartTest extends AgentsTestCase
{
    public function test_guests_cannot_see_the_org_chart(): void
    {
        $this->actingAs($this->guest)->get('/agents')->assertForbidden();
    }

    public function test_members_see_it_read_only_and_owner_can_manage(): void
    {
        $orion = $this->agent('orion');

        $this->actingAs($this->member)->get('/agents')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('agents/index')
            ->where('can.manage', false)
            ->has('agents', 1)
            ->where('agents.0.id', $orion->id)
            ->where('manager_options', []));

        $this->actingAs($this->owner)->get('/agents')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('can.manage', true)
            ->where('owner.id', $this->owner->member_id)
            ->has('manager_options', 2));
    }

    public function test_owner_can_reassign_a_manager_and_it_is_audited(): void
    {
        $orion = $this->agent('orion');
        $scout = $this->agent('scout');

        $this->actingAs($this->owner)->patch("/agents/{$scout->id}/manager", ['manager_member_id' => $orion->member_id])
            ->assertSessionHasNoErrors();

        $this->assertSame($orion->member_id, $scout->fresh()->manager_member_id);
        $log = AuditLog::where('action', 'agent.reassigned')->first();
        $this->assertNotNull($log);
        $this->assertSame($scout->id, (int) $log->subject_id);
        $this->assertSame($orion->member_id, $log->outputs['manager_member_id']);

        // Back under Ben.
        $this->actingAs($this->owner)->patch("/agents/{$scout->id}/manager", ['manager_member_id' => $this->owner->member_id]);
        $this->assertSame($this->owner->member_id, $scout->fresh()->manager_member_id);
    }

    public function test_members_cannot_reassign(): void
    {
        $orion = $this->agent('orion');
        $scout = $this->agent('scout');

        $this->actingAs($this->member)->patch("/agents/{$scout->id}/manager", ['manager_member_id' => $orion->member_id])->assertForbidden();
        $this->assertSame($this->owner->member_id, $scout->fresh()->manager_member_id);
    }

    public function test_cycles_are_prevented(): void
    {
        $orion = $this->agent('orion');
        $scout = $this->agent('scout', ['manager_member_id' => $orion->member_id]);
        $atlas = $this->agent('atlas', ['manager_member_id' => $scout->member_id]);

        // Under itself.
        $this->actingAs($this->owner)->patch("/agents/{$orion->id}/manager", ['manager_member_id' => $orion->member_id])
            ->assertSessionHasErrors('manager_member_id');
        // Under a descendant (child, grandchild).
        $this->actingAs($this->owner)->patch("/agents/{$orion->id}/manager", ['manager_member_id' => $scout->member_id])
            ->assertSessionHasErrors('manager_member_id');
        $this->actingAs($this->owner)->patch("/agents/{$orion->id}/manager", ['manager_member_id' => $atlas->member_id])
            ->assertSessionHasErrors('manager_member_id');

        $this->assertSame($this->owner->member_id, $orion->fresh()->manager_member_id);
        $this->assertSame(0, AuditLog::where('action', 'agent.reassigned')->count());
    }

    public function test_a_personal_agent_cannot_be_a_manager_or_be_moved(): void
    {
        $scout = $this->agent('scout');
        $personal = $this->personalAgent($this->member, 'claude-sam');

        $this->actingAs($this->owner)->patch("/agents/{$scout->id}/manager", ['manager_member_id' => $personal->member_id])
            ->assertSessionHasErrors('manager_member_id');
        $this->actingAs($this->owner)->patch("/agents/{$personal->id}/manager", ['manager_member_id' => $this->owner->member_id])
            ->assertSessionHasErrors('manager_member_id');
    }

    public function test_owner_can_resume_a_circuit_broken_agent(): void
    {
        $orion = $this->agent('orion', ['status' => 'paused', 'consecutive_failures' => 3, 'paused_reason' => 'Circuit breaker']);

        $this->actingAs($this->member)->post("/agents/{$orion->id}/resume")->assertForbidden();
        $this->assertSame('paused', $orion->fresh()->status);

        $this->actingAs($this->owner)->post("/agents/{$orion->id}/resume")->assertSessionHasNoErrors();
        $fresh = $orion->fresh();
        $this->assertSame('idle', $fresh->status);
        $this->assertSame(0, $fresh->consecutive_failures);
        $this->assertNull($fresh->paused_reason);
        $this->assertSame(1, AuditLog::where('action', 'agent.resumed')->count());
    }

    public function test_owner_can_register_an_external_agent_and_lands_on_its_connection_page(): void
    {
        $response = $this->actingAs($this->owner)->post('/agents/external', [
            'name' => 'Scout', 'handle' => 'scout', 'role' => 'Research', 'manager_member_id' => $this->owner->member_id,
        ]);

        $agent = Agent::query()->whereHas('member', fn ($q) => $q->where('handle', 'scout'))->firstOrFail();
        $response->assertRedirect("/agents/{$agent->id}/connection");
        $this->assertTrue($agent->isExternal());
        $this->assertSame('workspace', $agent->scope);

        $this->actingAs($this->member)->post('/agents/external', ['name' => 'X', 'handle' => 'xx'])->assertForbidden();
    }
}
