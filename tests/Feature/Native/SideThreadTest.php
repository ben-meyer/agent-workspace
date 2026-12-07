<?php

namespace Tests\Feature\Native;

use App\Models\Message;
use App\Models\Run;
use App\Models\Thread;
use App\Services\Messaging\MessagePoster;
use App\Services\Orchestration\RunManager;
use Laravel\Ai\AnonymousAgent;

class SideThreadTest extends NativeTestCase
{
    protected function say($agent, Thread $thread, string $text): Message
    {
        return app(MessagePoster::class)->post($agent->member, $this->channel, $thread, $text, ['wake' => false]);
    }

    protected function humanThread(): Thread
    {
        $root = app(MessagePoster::class)->post($this->owner->member, $this->channel, null, 'Compare vendors please', ['wake' => false]);

        return Thread::create(['channel_id' => $this->channel->id, 'root_message_id' => $root->id, 'last_activity_at' => now()]);
    }

    public function test_more_than_two_agent_messages_move_to_a_side_thread_with_a_notice(): void
    {
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas');
        $thread = $this->humanThread();

        $m1 = $this->say($scout, $thread, '@atlas which embedding models?');
        $m2 = $this->say($atlas, $thread, 'green-embedding and one more');
        $this->assertNull(Thread::where('is_side_thread', true)->first(), 'two messages are not enough');
        $m3 = $this->say($scout, $thread, 'thanks, what dimension?');

        $side = Thread::where('is_side_thread', true)->firstOrFail();
        $this->assertSame($thread->id, $side->parent_thread_id);
        $this->assertSame($m1->id, $side->root_message_id);
        $this->assertSame($thread->id, $m1->fresh()->thread_id);
        $this->assertSame($side->id, $m2->fresh()->thread_id);
        $this->assertSame($side->id, $m3->fresh()->thread_id);
        $notice = Message::where('thread_id', $thread->id)->where('kind', 'system')->firstOrFail();
        $this->assertSame('Agents are working this out in a side thread.', $notice->body);
        $this->assertSame($side->id, $notice->meta['side_thread_id']);

        // The exchange carries on: the next agent message in the parent is pulled into the side thread.
        $m4 = $this->say($atlas, $thread, '1024');
        $this->assertSame($side->id, $m4->fresh()->thread_id);
        $this->assertSame(1, Thread::where('is_side_thread', true)->count());
    }

    public function test_a_human_message_ends_the_exchange_and_one_agent_talking_is_not_an_exchange(): void
    {
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas');
        $thread = $this->humanThread();
        foreach (range(1, 4) as $i) {
            $this->say($scout, $thread, "update {$i}");
        }
        $this->assertSame(0, Thread::where('is_side_thread', true)->count());

        app(MessagePoster::class)->post($this->owner->member, $this->channel, $thread, 'ok go on', ['wake' => false]);
        $this->say($atlas, $thread, 'hi');
        $this->assertSame(0, Thread::where('is_side_thread', true)->count());
    }

    public function test_active_runs_follow_the_exchange_and_a_summary_is_posted_when_runs_finish(): void
    {
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas');
        $thread = $this->humanThread();
        $this->say($scout, $thread, '@atlas which models?');
        $this->say($atlas, $thread, 'two models');
        $m3 = $this->say($scout, $thread, '@atlas and the price?');
        $run = Run::create(['agent_id' => $atlas->id, 'channel_id' => $this->channel->id, 'thread_id' => $thread->id, 'trigger_message_id' => $m3->id, 'status' => Run::QUEUED]);
        // The mover ran before the run existed in this setup; simulate the order of a real wake by re-running it.
        app(\App\Services\Messaging\SideThreadMover::class)->maybeMove($this->say($atlas, $thread, 'price is 0.5'));
        $side = Thread::where('is_side_thread', true)->firstOrFail();
        $run->update(['thread_id' => $side->id]);
        app(RunManager::class)->start($run);

        AnonymousAgent::fake(['Scout asked Atlas about embedding models and prices; Atlas answered: two models at 0.5.']);
        app(RunManager::class)->finish($run, Run::COMPLETED, 'done');

        $summary = Message::where('thread_id', $thread->id)->where('kind', 'summary')->firstOrFail();
        $this->assertStringContainsString('two models at 0.5', $summary->body);
        $this->assertSame($side->id, $summary->meta['side_thread_id']);

        // Finishing again with nothing new does not post a second summary.
        app(\App\Services\NativeAgents\SideThreadSummarizer::class)->summarize($side->id);
        $this->assertSame(1, Message::where('thread_id', $thread->id)->where('kind', 'summary')->count());
    }

    public function test_summary_falls_back_when_the_model_fails(): void
    {
        $scout = $this->agent('scout');
        $atlas = $this->agent('atlas');
        $thread = $this->humanThread();
        $this->say($scout, $thread, 'a');
        $this->say($atlas, $thread, 'b');
        $this->say($scout, $thread, 'c');
        $side = Thread::where('is_side_thread', true)->firstOrFail();
        AnonymousAgent::fake(fn () => throw new \RuntimeException('down'));

        app(\App\Services\NativeAgents\SideThreadSummarizer::class)->summarize($side->id);

        $this->assertStringContainsString('exchanged 3 messages', Message::where('kind', 'summary')->firstOrFail()->body);
    }
}
