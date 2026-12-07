<?php

namespace Tests\Feature\Core;

use App\Jobs\RunNativeAgent;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\Member;
use App\Models\Message;
use App\Models\MessageMention;
use App\Models\Run;
use App\Models\Setting;
use App\Models\Thread;
use App\Models\User;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\BudgetGuard;
use App\Services\Messaging\MessagePoster;
use App\Services\Orchestration\LoopGuard;
use App\Services\Orchestration\RunManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\TestCase;

class OrchestrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([RunNativeAgent::class]);
        $this->owner = User::factory()->create(['role' => User::OWNER, 'name' => 'Ben Meyer']);
        $this->owner->ensureMember();
        $this->channel = Channel::create(['name' => 'research']);
        $this->channel->members()->attach($this->owner->member_id);
    }

    protected function agent(string $handle, array $attrs = []): Agent
    {
        $member = Member::create(['kind' => Member::AGENT, 'handle' => $handle, 'name' => ucfirst($handle)]);
        $agent = Agent::create(array_merge([
            'member_id' => $member->id,
            'type' => Agent::NATIVE,
            'manager_member_id' => $this->owner->member_id,
            'wake_policy' => 'channel',
            'monthly_run_limit' => 100,
            'monthly_post_limit' => 100,
        ], $attrs));
        $this->channel->members()->attach($member->id);

        return $agent;
    }

    protected function say(Member $author, string $body, ?Thread $thread = null, ?Run $run = null): Message
    {
        return app(MessagePoster::class)->post($author, $this->channel, $thread, $body, ['run' => $run]);
    }

    public function test_mention_wakes_native_agent_and_opens_a_thread(): void
    {
        $scout = $this->agent('scout');

        $message = $this->say($this->owner->member, '@scout what does the SDK support?');

        $run = Run::firstOrFail();
        $this->assertSame($scout->id, $run->agent_id);
        $this->assertSame($this->owner->id, $run->invoker_user_id);
        $this->assertSame(Run::RUNNING, $run->status);
        $this->assertNotNull($run->thread_id);
        $this->assertSame($message->id, Thread::find($run->thread_id)->root_message_id);
        $this->assertSame(MessageMention::WOKEN, $message->mentions()->first()->outcome);
        Queue::assertPushed(RunNativeAgent::class);
        $this->assertSame(1, $scout->currentUsage()->runs);
    }

    public function test_mention_without_wake_permission_does_not_wake(): void
    {
        $atlas = $this->agent('atlas', ['wake_policy' => 'named']);
        $sam = User::factory()->create(['role' => User::MEMBER, 'name' => 'Sam Rivera']);
        $this->channel->members()->attach($sam->ensureMember()->id);

        $message = $this->say($sam->member, '@atlas compare providers');

        $this->assertSame(0, Run::count());
        $this->assertSame(MessageMention::NO_PERMISSION, $message->mentions()->first()->outcome);
        $this->assertStringContainsString('Nobody has been allowed', $message->fresh()->meta['wake_notes'][0]['note']);
    }

    public function test_offline_external_agent_queues_the_mention(): void
    {
        $orion = $this->agent('orion', ['type' => Agent::EXTERNAL]);

        $message = $this->say($this->owner->member, '@orion chase the open items');

        $run = Run::firstOrFail();
        $this->assertSame(Run::QUEUED, $run->status);
        $this->assertSame(MessageMention::QUEUED_OFFLINE, $message->mentions()->first()->outcome);
        $this->assertSame('offline', $orion->reachability());
    }

    public function test_zero_budget_blocks_wakes(): void
    {
        $this->agent('idle', ['monthly_run_limit' => 0]);

        $message = $this->say($this->owner->member, '@idle hello');

        $this->assertSame(0, Run::count());
        $this->assertSame(MessageMention::LIMIT, $message->mentions()->first()->outcome);
    }

    public function test_delegation_creates_child_run_with_depth_and_handoff_card(): void
    {
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas', ['manager_member_id' => $scout->member_id, 'wake_policy' => 'named']);
        $this->say($this->owner->member, '@scout research embeddings');
        $parent = Run::firstOrFail();

        $this->say($scout->member, '@atlas which embedding models does GreenPT offer?', $parent->thread, $parent);

        $child = Run::where('agent_id', $atlas->id)->firstOrFail();
        $this->assertSame(1, $child->depth);
        $this->assertSame($parent->id, $child->parent_run_id);
        $this->assertSame($this->owner->id, $child->invoker_user_id);
        $this->assertSame($scout->id, $child->delegated_by_agent_id);
        $this->assertTrue(Message::where('kind', Message::KIND_HANDOFF)->exists());
    }

    public function test_depth_limit_refuses_handoff_and_escalates(): void
    {
        Setting::put('limits.delegation_depth', 1);
        $a = $this->agent('alpha');
        $b = $this->agent('bravo', ['manager_member_id' => $a->member_id]);
        $c = $this->agent('charlie', ['manager_member_id' => $b->member_id]);
        $this->say($this->owner->member, '@alpha go');
        $runA = Run::where('agent_id', $a->id)->firstOrFail();
        $this->say($a->member, '@bravo go deeper', $runA->thread, $runA);
        $runB = Run::where('agent_id', $b->id)->firstOrFail();

        $msg = $this->say($b->member, '@charlie even deeper', $runB->thread, $runB);

        $this->assertFalse(Run::where('agent_id', $c->id)->exists());
        $this->assertSame(MessageMention::LIMIT, $msg->mentions()->first()->outcome);
    }

    public function test_agent_turn_limit_pauses_thread_and_asks_invoker(): void
    {
        Setting::put('limits.agent_turns_without_human', 2);
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas');
        $this->say($this->owner->member, '@scout start');
        $run = Run::firstOrFail();
        $thread = $run->thread;
        $this->say($scout->member, 'thinking', $thread, $run);
        $this->say($scout->member, 'still thinking', $thread, $run);

        $this->say($scout->member, '@atlas help', $thread->fresh(), $run);

        $this->assertNotNull($thread->fresh()->paused_at);
        $approval = Approval::where('kind', Approval::PAUSED_THREAD)->firstOrFail();
        $this->assertSame($this->owner->id, $approval->approver_user_id);
    }

    public function test_pair_exchange_counter(): void
    {
        $a = $this->agent('alpha');
        $b = $this->agent('bravo');
        $thread = Thread::create(['channel_id' => $this->channel->id]);
        foreach (range(1, 4) as $i) {
            Message::create(['channel_id' => $this->channel->id, 'thread_id' => $thread->id, 'author_member_id' => ($i % 2 ? $a : $b)->member_id, 'body' => "m{$i}"]);
        }

        $this->assertSame(2, LoopGuard::pairExchanges($thread));
    }

    public function test_action_limit_breaches_run_and_circuit_breaker_pauses_agent(): void
    {
        Setting::put('limits.actions_per_run', 1);
        Setting::put('limits.circuit_breaker_failures', 1);
        $scout = $this->agent('scout');
        $this->say($this->owner->member, '@scout go');
        $run = Run::firstOrFail();
        $manager = app(RunManager::class);

        $this->assertTrue($manager->action($run, 'one'));
        $this->assertFalse($manager->action($run->fresh(), 'two'));

        $this->assertSame(Run::BREACHED, $run->fresh()->status);
        $this->assertSame('paused', $scout->fresh()->status);
        $this->assertTrue(Approval::where('kind', Approval::ESCALATION)->exists());
    }

    public function test_approvals_route_to_invoker_and_always_allow_short_circuits(): void
    {
        $scout = $this->agent('scout');
        $this->say($this->owner->member, '@scout go');
        $run = Run::firstOrFail();
        $service = app(ApprovalService::class);
        $handled = [];
        $service->handle(Approval::TOOL_CALL, function (Approval $a, string $decision) use (&$handled) {
            $handled[] = $decision;
        });

        $approval = $service->request(['kind' => Approval::TOOL_CALL, 'run' => $run, 'title' => 'Scout wants to write', 'action_summary' => 'Write a note', 'always_allow_key' => 'tool:workspace/write_kb_item']);
        $this->assertSame($this->owner->id, $approval->approver_user_id);
        $this->assertSame(Run::WAITING_APPROVAL, $run->fresh()->status);

        $service->decide($approval, 'always_allow', $this->owner);
        $second = $service->request(['kind' => Approval::TOOL_CALL, 'run' => $run, 'title' => 'again', 'action_summary' => 'Write again', 'always_allow_key' => 'tool:workspace/write_kb_item']);

        $this->assertSame(Approval::APPROVED, $second->status);
        $this->assertSame(['always_allow', 'approve'], $handled);
    }

    public function test_post_budget_is_enforced_for_agents(): void
    {
        $scout = $this->agent('scout', ['monthly_post_limit' => 1]);
        $this->say($scout->member, 'first');

        $this->expectException(\RuntimeException::class);
        $this->say($scout->member, 'second');
    }

    public function test_budget_meter_and_warning(): void
    {
        $scout = $this->agent('scout', ['monthly_run_limit' => 5]);
        foreach (range(1, 4) as $_) {
            BudgetGuard::recordRun($scout);
        }

        $this->assertEqualsWithDelta(0.8, BudgetGuard::meter($scout)['ratio'], 0.001);
        $this->assertTrue($scout->currentUsage()->warned_80);
    }

    public function test_audit_log_is_append_only(): void
    {
        $this->say($this->owner->member, 'hello');
        $log = AuditLog::where('action', 'message.posted')->firstOrFail();

        $this->expectException(LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    public function test_stopping_a_run(): void
    {
        $this->agent('scout');
        $this->say($this->owner->member, '@scout go');
        $run = Run::firstOrFail();

        app(RunManager::class)->stop($run, $this->owner->member);

        $this->assertSame(Run::STOPPED, $run->fresh()->status);
        $this->assertSame('idle', $run->agent->fresh()->status);
    }

    public function test_queued_runs_drain_when_capacity_frees(): void
    {
        Setting::put('limits.concurrent_runs', 1);
        $scout = $this->agent('scout');
        $this->say($this->owner->member, '@scout one');
        $this->say($this->owner->member, '@scout two');
        [$first, $second] = Run::orderBy('id')->get()->all();
        $this->assertSame(Run::QUEUED, $second->status);

        app(RunManager::class)->finish($first, Run::COMPLETED, 'done');

        $this->assertSame(Run::RUNNING, $second->fresh()->status);
    }
}
