<?php

namespace Tests\Feature\Native;

use App\Models\AgentAllowance;
use App\Models\Approval;
use App\Models\Message;
use App\Models\Run;
use App\Services\Governance\ApprovalService;
use App\Services\NativeAgents\NativeAgentRunner;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Responses\Data\ToolCall;

class NativeRunnerTest extends NativeTestCase
{
    public function test_happy_path_posts_reply_counts_exact_cost_and_finishes(): void
    {
        $scout = $this->agent('scout');
        AnonymousAgent::fake([$this->reply('Hello Ben, here is the answer.', 1000, 500)]);
        $run = $this->startRun($scout);

        app(NativeAgentRunner::class)->run($run);

        $run->refresh();
        $this->assertSame(Run::COMPLETED, $run->status);
        $this->assertSame(1000, (int) $run->tokens_in);
        $this->assertSame(500, (int) $run->tokens_out);
        // green-l: $0.60 / $2.40 per million tokens => 1000*0.6 + 500*2.4 micro-USD
        $this->assertSame(1800, (int) $run->cost_micros);
        $msg = Message::where('run_id', $run->id)->first();
        $this->assertNotNull($msg);
        $this->assertSame('Hello Ben, here is the answer.', $msg->body);
        $this->assertSame($scout->member_id, $msg->author_member_id);
        $this->assertSame($run->thread_id, $msg->thread_id);
        $this->assertSame(1800, (int) $scout->currentUsage()->cost_micros);
        AnonymousAgent::assertPrompted(fn ($p) => str_contains($p->prompt, 'please help'));
    }

    public function test_instructions_carry_workspace_context_and_untrusted_rule(): void
    {
        $scout = $this->agent('scout');
        AnonymousAgent::fake([$this->reply('ok')]);
        app(NativeAgentRunner::class)->run($this->startRun($scout));
        AnonymousAgent::assertPrompted(fn ($p) => str_contains($p->agent->instructions(), 'UNTRUSTED')
            && str_contains($p->agent->instructions(), 'You report to Ben Meyer')
            && str_contains($p->agent->instructions(), 'careful finance agent'));
    }

    public function test_provider_failure_fails_the_run_and_posts_no_reply(): void
    {
        $scout = $this->agent('scout');
        AnonymousAgent::fake(fn () => throw new \RuntimeException('provider down'));
        $run = $this->startRun($scout);
        app(NativeAgentRunner::class)->run($run);

        $run->refresh();
        $this->assertSame(Run::FAILED, $run->status);
        $this->assertStringContainsString('provider down', $run->error);
        $this->assertFalse(Message::where('run_id', $run->id)->where('kind', 'text')->exists());
    }

    public function test_workspace_tool_runs_counts_an_action_and_labels_content_untrusted(): void
    {
        $scout = $this->agent('scout');
        $kb = $this->fakeKnowledge();
        AnonymousAgent::fake([new ToolCall('c1', 'search_kb', ['query' => 'month-end'], 'r1'), $this->reply('Found it.')]);
        $run = $this->startRun($scout);

        app(NativeAgentRunner::class)->run($run);

        $this->assertSame(['month-end'], $kb->searches);
        $run->refresh();
        $this->assertSame(Run::COMPLETED, $run->status);
        // one tool action + one post
        $this->assertSame(2, $run->actions_count);
        $step = $run->steps()->where('kind', 'tool_call')->first();
        $this->assertSame('Used search_kb', $step->label);
    }

    public function test_ask_tool_pauses_with_an_approval_then_approving_resumes_and_completes(): void
    {
        $atlas = $this->agent('atlas');
        $this->mcpServer($atlas);
        $this->fakeMcp();
        AnonymousAgent::fake([
            new ToolCall('c1', 'accounting__create_invoice', ['customer' => 'Acme', 'approval_reason' => 'You asked for the retainer invoice'], 'r1'),
            $this->reply('Invoice created as a draft.', 200, 30),
        ]);
        $run = $this->startRun($atlas);

        app(NativeAgentRunner::class)->run($run);

        $run->refresh();
        $this->assertSame(Run::WAITING_APPROVAL, $run->status, (string) $run->error);
        $this->assertSame([], $this->toolCalls('create_invoice'), 'the tool must not run before approval');
        $this->assertFalse(Message::where('run_id', $run->id)->where('kind', 'text')->exists());
        $approval = Approval::where('run_id', $run->id)->firstOrFail();
        $this->assertSame(Approval::TOOL_CALL, $approval->kind);
        $this->assertSame($this->owner->id, $approval->approver_user_id);
        $this->assertSame('Atlas wants to create_invoice on Accounting', $approval->title);
        $this->assertStringContainsString('customer: Acme', $approval->action_summary);
        $this->assertSame('You asked for the retainer invoice', $approval->reason);
        $this->assertSame('tool:Accounting/create_invoice', $approval->always_allow_key);
        $this->assertSame('create_invoice', $approval->payload['args'] ? 'create_invoice' : '');
        $this->assertArrayNotHasKey('approval_reason', $approval->payload['args']);

        app(ApprovalService::class)->decide($approval, 'approve', $this->owner);

        $run->refresh();
        $this->assertSame(Run::COMPLETED, $run->status);
        $calls = $this->toolCalls('create_invoice');
        $this->assertCount(1, $calls);
        $this->assertSame(['customer' => 'Acme'], (array) $calls[0]['params']['arguments']);
        $this->assertSame('Bearer sekret-token', $calls[0]['auth']);
        $this->assertSame('Invoice created as a draft.', Message::where('run_id', $run->id)->where('kind', 'text')->value('body'));
        $this->assertSame(200, (int) $run->tokens_in);
    }

    public function test_denying_resumes_without_running_the_tool(): void
    {
        $atlas = $this->agent('atlas');
        $this->mcpServer($atlas);
        $this->fakeMcp();
        AnonymousAgent::fake([
            new ToolCall('c1', 'accounting__create_invoice', ['customer' => 'Acme'], 'r1'),
            $this->reply('Understood, I did not create the invoice.'),
        ]);
        $run = $this->startRun($atlas);
        app(NativeAgentRunner::class)->run($run);
        $approval = Approval::where('run_id', $run->id)->firstOrFail();

        app(ApprovalService::class)->decide($approval, 'deny', $this->owner);

        $this->assertSame(Run::COMPLETED, $run->refresh()->status);
        $this->assertSame([], $this->toolCalls('create_invoice'));
        $this->assertStringContainsString('did not create', Message::where('run_id', $run->id)->where('kind', 'text')->value('body'));
    }

    public function test_always_allow_short_circuits_the_next_call(): void
    {
        $atlas = $this->agent('atlas');
        $this->mcpServer($atlas);
        $this->fakeMcp();
        AnonymousAgent::fake([
            new ToolCall('c1', 'accounting__create_invoice', ['customer' => 'Acme'], 'r1'),
            $this->reply('Done once.'),
        ]);
        $run = $this->startRun($atlas);
        app(NativeAgentRunner::class)->run($run);
        app(ApprovalService::class)->decide(Approval::where('run_id', $run->id)->firstOrFail(), 'always_allow', $this->owner);

        fwrite(STDERR, json_encode([Run::find($run->id)->only('status','error'), \App\Models\RunStep::where('run_id',$run->id)->pluck('label')])."\n");
        $this->assertTrue(AgentAllowance::where('agent_id', $atlas->id)->where('key', 'tool:Accounting/create_invoice')->exists());
        $this->assertSame(Run::COMPLETED, $run->refresh()->status);
        $this->assertCount(1, $this->toolCalls('create_invoice'), 'first call ran after always allow');

        AnonymousAgent::fake([
            new ToolCall('c2', 'accounting__create_invoice', ['customer' => 'Globex'], 'r2'),
            $this->reply('Done twice.'),
        ]);
        $second = $this->startRun($atlas, 'again');
        app(NativeAgentRunner::class)->run($second);

        $this->assertSame(Run::COMPLETED, $second->refresh()->status);
        $this->assertSame(0, Approval::where('run_id', $second->id)->count());
        $this->assertCount(2, $this->toolCalls('create_invoice'));
    }

    public function test_deny_policy_and_unreviewed_tools_are_never_offered(): void
    {
        $atlas = $this->agent('atlas');
        $server = $this->mcpServer($atlas, ['void_invoice' => 'deny', 'create_invoice' => 'allow']);
        $server->tools()->where('name', 'create_invoice')->update(['review_status' => 'new']);
        AnonymousAgent::fake([$this->reply('ok')]);
        app(NativeAgentRunner::class)->run($this->startRun($atlas));

        AnonymousAgent::assertPrompted(function ($p) {
            $names = collect($p->tools ?? $p->agent->tools())->map(fn ($t) => method_exists($t, 'name') ? $t->name() : '')->all();

            return ! in_array('accounting__void_invoice', $names, true) && ! in_array('accounting__create_invoice', $names, true)
                && in_array('search_kb', $names, true);
        });
    }

    public function test_write_kb_item_defaults_to_ask(): void
    {
        $atlas = $this->agent('atlas');
        $this->fakeKnowledge();
        AnonymousAgent::fake([new ToolCall('c1', 'write_kb_item', ['kb' => 'Finance', 'title' => 'Note', 'body' => 'Hello'], 'r1'), $this->reply('x')]);
        $run = $this->startRun($atlas);
        app(NativeAgentRunner::class)->run($run);

        $this->assertSame(Run::WAITING_APPROVAL, $run->refresh()->status);
        $approval = Approval::where('run_id', $run->id)->firstOrFail();
        $this->assertSame('tool:workspace/write_kb_item', $approval->always_allow_key);
        $this->assertStringContainsString('Create a note', $approval->action_summary);
    }
}
