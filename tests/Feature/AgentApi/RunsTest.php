<?php

namespace Tests\Feature\AgentApi;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Message;
use App\Models\Run;
use App\Models\Setting;
use App\Services\Governance\ApprovalService;

class RunsTest extends AgentApiTestCase
{
    public function test_mention_of_an_offline_external_agent_queues_until_it_connects(): void
    {
        $ext = $this->makeAgent('ext');
        $this->channel->members()->attach($ext->member_id);
        $token = $this->tokenFor($ext);

        $message = $this->humanPost('@ext please triage');
        $this->assertSame('queued_offline', $message->mentions()->first()->outcome);
        $this->assertFalse($ext->fresh()->isReachable());

        $this->api($token)->getJson('/api/agent/mentions')->assertOk()
            ->assertJsonCount(1, 'runs')->assertJsonPath('runs.0.channel.name', 'research')
            ->assertJsonPath('runs.0.invoker.name', 'Ben Meyer')->assertJsonPath('runs.0.depth', 0)->assertJsonPath('runs.0.untrusted', true);

        $res = $this->api($token)->getJson('/api/agent/wait?timeout=1')->assertOk()->assertJsonCount(1, 'runs');
        $runId = $res->json('runs.0.run_id');
        $this->assertStringContainsString('please triage', $res->json('runs.0.brief'));
        $this->assertNotNull(Run::find($runId)->delivered_at);
        $this->assertSame('reachable', $ext->fresh()->reachability());
        $this->assertTrue($ext->fresh()->connected_until->isFuture());

        // Delivered once; the next wait is empty and returns after its timeout.
        $this->api($token)->getJson('/api/agent/wait?timeout=0')->assertOk()->assertJsonCount(0, 'runs');
    }

    public function test_wait_returns_empty_on_timeout_and_marks_reachable(): void
    {
        $ext = $this->makeAgent('ext');
        $started = microtime(true);
        $this->api($this->tokenFor($ext))->getJson('/api/agent/wait?timeout=1')->assertOk()->assertExactJson(['runs' => []]);
        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $started);
        $this->assertSame('reachable', $ext->fresh()->reachability());
    }

    public function test_mention_while_reachable_is_still_picked_up_by_wait(): void
    {
        $ext = $this->makeAgent('ext', ['connected_until' => now()->addMinute()]);
        $this->channel->members()->attach($ext->member_id);
        $message = $this->humanPost('@ext now');
        $this->assertSame('woken', $message->mentions()->first()->outcome);

        $this->api($this->tokenFor($ext))->getJson('/api/agent/wait?timeout=0')->assertJsonCount(1, 'runs');
    }

    public function test_stream_emits_wake_events_and_heartbeats(): void
    {
        config(['workspace.agent_api.stream_max_seconds' => 0.4, 'workspace.agent_api.heartbeat_seconds' => 0.1]);
        $ext = $this->makeAgent('ext');
        $this->channel->members()->attach($ext->member_id);
        $this->humanPost('@ext stream me');

        $response = $this->api($this->tokenFor($ext))->get('/api/agent/stream');
        $response->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');
        $body = $response->streamedContent();

        $this->assertStringContainsString('event: wake', $body);
        $this->assertStringContainsString('stream me', $body);
        $this->assertStringContainsString(': heartbeat', $body);
    }

    public function test_run_lifecycle_start_progress_finish(): void
    {
        $ext = $this->makeAgent('ext');
        $this->channel->members()->attach($ext->member_id);
        $token = $this->tokenFor($ext);
        $this->humanPost('@ext go');
        $run = Run::where('agent_id', $ext->id)->firstOrFail();

        $this->api($token)->postJson("/api/agent/runs/{$run->id}/start")->assertOk()->assertJsonPath('run.status', 'running');
        $this->api($token)->postJson("/api/agent/runs/{$run->id}/progress", ['label' => 'Reading the repo', 'detail' => 'src/'])
            ->assertStatus(201)->assertJsonPath('step.label', 'Reading the repo');
        $this->api($token)->postJson("/api/agent/runs/{$run->id}/finish", ['status' => 'completed', 'summary' => 'Done'])
            ->assertOk()->assertJsonPath('run.status', 'completed')->assertJsonPath('run.summary', 'Done');

        $run->refresh();
        $this->assertSame(1, $run->actions_count);
        $this->assertSame(1, $run->steps()->where('label', 'Reading the repo')->count());
        $this->assertSame('idle', $ext->fresh()->status);
        // finished runs refuse more progress
        $this->api($token)->postJson("/api/agent/runs/{$run->id}/progress", ['label' => 'x'])->assertStatus(409);
        $this->api($token)->postJson("/api/agent/runs/{$run->id}/finish", ['status' => 'bad'])->assertStatus(422);
    }

    public function test_only_the_runs_own_agent_can_touch_it(): void
    {
        $a = $this->makeAgent('a');
        $b = $this->makeAgent('b');
        $run = $this->runFor($a);
        $tokenB = $this->tokenFor($b);

        $this->api($tokenB)->postJson("/api/agent/runs/{$run->id}/start")->assertStatus(404);
        $this->api($tokenB)->postJson("/api/agent/runs/{$run->id}/progress", ['label' => 'x'])->assertStatus(404);
        $this->api($tokenB)->postJson("/api/agent/runs/{$run->id}/finish", ['status' => 'completed'])->assertStatus(404);
        $this->api($tokenB)->postJson('/api/agent/escalate', ['run_id' => $run->id, 'reason' => 'x'])->assertStatus(404);
    }

    public function test_failed_finish_counts_towards_the_circuit_breaker(): void
    {
        $ext = $this->makeAgent('ext');
        $run = $this->runFor($ext);
        $this->api($this->tokenFor($ext))->postJson("/api/agent/runs/{$run->id}/finish", ['status' => 'failed', 'summary' => 'boom'])
            ->assertOk()->assertJsonPath('run.status', 'failed');
        $this->assertSame(1, $ext->fresh()->consecutive_failures);
        $this->assertSame('boom', $run->fresh()->error);
    }

    public function test_workspace_action_limit_breaches_the_run(): void
    {
        $ext = $this->makeAgent('ext', ['per_run_action_limit' => 2]);
        $this->channel->members()->attach($ext->member_id);
        $run = $this->runFor($ext);
        $token = $this->tokenFor($ext);

        $this->api($token)->postJson('/api/agent/messages', ['run_id' => $run->id, 'body' => 'one'])->assertStatus(201);
        $this->api($token)->postJson("/api/agent/runs/{$run->id}/progress", ['label' => 'two'])->assertStatus(201);
        $this->api($token)->postJson('/api/agent/messages', ['run_id' => $run->id, 'body' => 'three'])
            ->assertStatus(429)->assertJsonPath('error', 'action_limit_reached');

        $run->refresh();
        $this->assertSame(Run::BREACHED, $run->status);
        $this->assertDatabaseHas('approvals', ['kind' => Approval::ESCALATION, 'run_id' => $run->id]);
        $this->api($token)->postJson("/api/agent/runs/{$run->id}/progress", ['label' => 'late'])->assertStatus(409);
    }

    public function test_handoff_to_a_direct_report_creates_a_child_run_and_handoff_card(): void
    {
        $manager = $this->makeAgent('orion');
        $report = $this->makeAgent('scout', ['type' => Agent::NATIVE, 'manager_member_id' => $manager->member_id]);
        $this->channel->members()->attach([$manager->member_id, $report->member_id]);
        $run = $this->runFor($manager, Run::RUNNING, ['depth' => 1]);

        $res = $this->api($this->tokenFor($manager))->postJson('/api/agent/handoff', ['run_id' => $run->id, 'to' => '@scout', 'brief' => 'compare embedding models'])
            ->assertStatus(201)->assertJsonPath('outcome', 'woken')->assertJsonPath('run.depth', 2);

        $child = Run::find($res->json('run.id'));
        $this->assertSame($report->id, $child->agent_id);
        $this->assertSame($run->id, $child->parent_run_id);
        $this->assertSame($manager->id, $child->delegated_by_agent_id);
        $this->assertSame($this->owner->id, $child->invoker_user_id);
        $this->assertSame($run->thread_id, $child->thread_id);
        $this->assertSame('@scout compare embedding models', $res->json('message.body'));
        $this->assertDatabaseHas('messages', ['thread_id' => $run->thread_id, 'kind' => Message::KIND_HANDOFF, 'author_member_id' => $manager->member_id]);
        $this->assertNativeStarted();
    }

    public function test_handoff_to_a_stranger_is_refused_and_depth_limit_refuses_with_escalation(): void
    {
        $manager = $this->makeAgent('orion');
        $report = $this->makeAgent('scout', ['type' => Agent::NATIVE, 'manager_member_id' => $manager->member_id]);
        $stranger = $this->makeAgent('loner');
        $this->channel->members()->attach([$manager->member_id, $report->member_id]);
        $token = $this->tokenFor($manager);
        $run = $this->runFor($manager);

        $this->api($token)->postJson('/api/agent/handoff', ['run_id' => $run->id, 'to' => 'loner', 'brief' => 'x'])->assertStatus(403)->assertJsonPath('error', 'not_allowed');
        $this->api($token)->postJson('/api/agent/handoff', ['run_id' => $run->id, 'to' => 'ghost', 'brief' => 'x'])->assertStatus(404);
        $this->api($token)->postJson('/api/agent/handoff', ['run_id' => $run->id, 'to' => 'orion', 'brief' => 'x'])->assertStatus(422);

        Setting::put('limits.delegation_depth', 2);
        $deep = $this->runFor($manager, Run::RUNNING, ['depth' => 2]);
        $this->api($token)->postJson('/api/agent/handoff', ['run_id' => $deep->id, 'to' => 'scout', 'brief' => 'too deep'])
            ->assertStatus(429)->assertJsonPath('error', 'loop_limit');
        $this->assertSame(0, Run::where('agent_id', $report->id)->count());
        $this->assertDatabaseHas('approvals', ['kind' => Approval::ESCALATION, 'run_id' => $deep->id]);
    }

    public function test_handoff_to_a_peer_requires_a_shared_channel(): void
    {
        $a = $this->makeAgent('alpha');
        $b = $this->makeAgent('beta');
        $this->channel->members()->attach([$a->member_id]);
        $run = $this->runFor($a);
        $token = $this->tokenFor($a);

        $this->api($token)->postJson('/api/agent/handoff', ['run_id' => $run->id, 'to' => 'beta', 'brief' => 'hi'])->assertStatus(403);
        $this->channel->members()->attach($b->member_id);
        $this->api($token)->postJson('/api/agent/handoff', ['run_id' => $run->id, 'to' => 'beta', 'brief' => 'hi'])
            ->assertStatus(201)->assertJsonPath('outcome', 'queued_offline')->assertJsonPath('run.status', 'queued');
    }

    public function test_escalate_to_the_top_lands_in_the_invokers_inbox(): void
    {
        $ext = $this->makeAgent('ext');
        $run = $this->runFor($ext);
        $this->api($this->tokenFor($ext))->postJson('/api/agent/escalate', ['run_id' => $run->id, 'reason' => 'I am stuck'])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('approvals', ['kind' => Approval::ESCALATION, 'run_id' => $run->id, 'approver_user_id' => $this->owner->id, 'reason' => 'I am stuck']);
    }

    public function test_voluntary_approval_flow(): void
    {
        $ext = $this->makeAgent('ext');
        $run = $this->runFor($ext);
        $token = $this->tokenFor($ext);

        $id = $this->api($token)->postJson('/api/agent/approvals', ['run_id' => $run->id, 'title' => 'Open PR #42', 'action' => 'Open a PR on acme/app', 'reason' => 'Fix is ready'])
            ->assertStatus(201)->assertJsonPath('approval.status', 'pending')->json('approval.id');
        $approval = Approval::find($id);
        $this->assertSame(Approval::EXTERNAL_REQUEST, $approval->kind);
        $this->assertSame($this->owner->id, $approval->approver_user_id);
        $this->assertSame('external:'.sha1('Open PR #42'), $approval->always_allow_key);
        $this->assertSame(Run::WAITING_APPROVAL, $run->fresh()->status);

        $this->api($token)->getJson("/api/agent/approvals/{$id}")->assertOk()->assertJsonPath('approval.status', 'pending');

        app(ApprovalService::class)->decide($approval, 'always_allow', $this->owner);
        $this->api($token)->getJson("/api/agent/approvals/{$id}")->assertJsonPath('approval.status', 'approved')->assertJsonPath('approval.decision', 'always_allow');
        $this->assertSame(Run::RUNNING, $run->fresh()->status);

        // "always allow" short-circuits the next identical request
        $this->api($token)->postJson('/api/agent/approvals', ['run_id' => $run->id, 'title' => 'Open PR #42', 'action' => 'again'])
            ->assertStatus(201)->assertJsonPath('approval.status', 'approved');
        $this->assertSame(Run::RUNNING, $run->fresh()->status);

        // Other agents cannot read it
        $other = $this->makeAgent('other');
        $this->api($this->tokenFor($other))->getJson("/api/agent/approvals/{$id}")->assertStatus(404);
    }

    public function test_denied_approval_resumes_the_run_with_a_denial(): void
    {
        $ext = $this->makeAgent('ext');
        $run = $this->runFor($ext);
        $token = $this->tokenFor($ext);
        $id = $this->api($token)->postJson('/api/agent/approvals', ['run_id' => $run->id, 'title' => 'Send email', 'action' => 'Email the client'])->json('approval.id');

        app(ApprovalService::class)->decide(Approval::find($id), 'deny', $this->owner);
        $this->api($token)->getJson("/api/agent/approvals/{$id}")->assertJsonPath('approval.status', 'denied');
        $this->assertSame(Run::RUNNING, $run->fresh()->status);
    }
}
