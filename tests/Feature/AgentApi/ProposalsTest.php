<?php

namespace Tests\Feature\AgentApi;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Member;
use App\Services\Governance\ApprovalService;
use App\Services\Knowledge\SkillLibrary;

class ProposalsTest extends AgentApiTestCase
{
    protected function proposal(array $over = []): array
    {
        return $over + [
            'name' => 'Pixel', 'handle' => 'pixel', 'role' => 'Designer', 'description' => 'Makes mocks',
            'monthly_run_limit' => 10, 'monthly_post_limit' => 20, 'monthly_cost_limit_micros' => 1_000_000,
        ];
    }

    public function test_proposal_validation_caps_budget_skills_and_personal_agents(): void
    {
        $this->mock(SkillLibrary::class, fn ($m) => $m->shouldReceive('attachedTo')->andReturn([['slug' => 'kb-writer']]));
        $orion = $this->makeAgent('orion', ['monthly_run_limit' => 50, 'monthly_post_limit' => 50, 'monthly_cost_limit_micros' => 5_000_000]);
        $token = $this->tokenFor($orion);

        $this->api($token)->postJson('/api/agent/proposals', $this->proposal(['monthly_run_limit' => 51]))->assertStatus(422)->assertJsonPath('error', 'exceeds_own_limit');
        $this->api($token)->postJson('/api/agent/proposals', $this->proposal(['monthly_cost_limit_micros' => 5_000_001]))->assertStatus(422);
        $this->api($token)->postJson('/api/agent/proposals', $this->proposal(['monthly_cost_limit_micros' => 0]))->assertStatus(422);
        $this->api($token)->postJson('/api/agent/proposals', $this->proposal(['skills' => ['secret-skill']]))->assertStatus(422)->assertJsonPath('error', 'exceeds_own_limit');
        $this->api($token)->postJson('/api/agent/proposals', $this->proposal(['handle' => 'Bad Handle']))->assertStatus(422);
        $this->api($token)->postJson('/api/agent/proposals', $this->proposal(['handle' => 'orion']))->assertStatus(422);

        $sam = $this->makeUser('Sam', 'sam@example.com');
        $personal = $this->makeAgent('cc', ['scope' => Agent::SCOPE_PERSONAL, 'principal_user_id' => $sam->id, 'scopes' => ['read', 'post']]);
        $this->api($this->tokenFor($personal))->postJson('/api/agent/proposals', $this->proposal())->assertStatus(403);

        $this->assertSame(0, Approval::where('kind', Approval::AGENT_PROPOSAL)->count());
    }

    public function test_approved_proposal_creates_the_agent_and_hands_over_the_token_once(): void
    {
        $this->mock(SkillLibrary::class, fn ($m) => $m->shouldReceive('attachedTo')->andReturn([]));
        $orion = $this->makeAgent('orion', ['scopes' => ['read', 'post', 'kb:read'], 'monthly_run_limit' => 50, 'monthly_post_limit' => 50, 'monthly_cost_limit_micros' => 5_000_000]);
        $token = $this->tokenFor($orion);

        $id = $this->api($token)->postJson('/api/agent/proposals', $this->proposal(['scopes' => ['read', 'post', 'kb:write']]))
            ->assertStatus(201)->assertJsonPath('approval.status', 'pending')->json('approval.id');
        $approval = Approval::find($id);
        $this->assertSame(Approval::AGENT_PROPOSAL, $approval->kind);
        $this->assertSame($this->owner->id, $approval->approver_user_id);
        $this->assertSame('pixel', $approval->payload['proposal']['handle']);

        $this->api($token)->getJson("/api/agent/proposals/{$id}")->assertOk()->assertExactJson(['status' => 'pending']);

        app(ApprovalService::class)->decide($approval, 'approve', $this->owner);

        $new = Agent::whereHas('member', fn ($q) => $q->where('handle', 'pixel'))->firstOrFail();
        $this->assertSame(Agent::EXTERNAL, $new->type);
        $this->assertSame(Agent::SCOPE_WORKSPACE, $new->scope);
        $this->assertSame($orion->member_id, $new->manager_member_id);
        $this->assertEqualsCanonicalizing(['read', 'post'], $new->scopes); // kb:write is not held by the proposer
        $this->assertSame(10, $new->monthly_run_limit);
        $this->assertSame(1_000_000, (int) $new->monthly_cost_limit_micros);
        $this->assertSame($this->owner->id, $new->created_by_user_id);
        $this->assertNotEmpty($approval->fresh()->payload['token_enc']);
        $this->assertStringNotContainsString('|', json_encode($approval->fresh()->payload['token_enc'])); // encrypted, not plain

        $res = $this->api($token)->getJson("/api/agent/proposals/{$id}")->assertOk()
            ->assertJsonPath('status', 'approved')->assertJsonPath('agent.handle', 'pixel');
        $plain = $res->json('token');
        $this->assertNotEmpty($plain);
        $this->assertArrayNotHasKey('token_enc', $approval->fresh()->payload);

        // second pickup: no token any more
        $again = $this->api($token)->getJson("/api/agent/proposals/{$id}")->assertOk()->assertJsonPath('token_collected', true);
        $this->assertNull($again->json('token'));

        // the issued token works and is the new agent's
        $this->api($plain)->getJson('/api/agent/me')->assertOk()->assertJsonPath('member.handle', 'pixel')->assertJsonPath('manager.handle', 'orion');
        // someone else's proposal is invisible
        $other = $this->makeAgent('other');
        $this->api($this->tokenFor($other))->getJson("/api/agent/proposals/{$id}")->assertStatus(404);
    }

    public function test_denied_proposal_creates_nothing(): void
    {
        $this->mock(SkillLibrary::class, fn ($m) => $m->shouldReceive('attachedTo')->andReturn([]));
        $orion = $this->makeAgent('orion');
        $token = $this->tokenFor($orion);
        $id = $this->api($token)->postJson('/api/agent/proposals', $this->proposal())->json('approval.id');

        app(ApprovalService::class)->decide(Approval::find($id), 'deny', $this->owner);
        $this->api($token)->getJson("/api/agent/proposals/{$id}")->assertJsonPath('status', 'denied');
        $this->assertNull(Member::where('handle', 'pixel')->first());
    }
}
