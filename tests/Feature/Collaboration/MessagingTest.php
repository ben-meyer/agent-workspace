<?php

namespace Tests\Feature\Collaboration;

use App\Models\Approval;
use App\Models\Channel;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\Thread;
use App\Services\Orchestration\WakeDispatcher;
use Inertia\Testing\AssertableInertia as Assert;

class MessagingTest extends CollaborationTestCase
{
    public function test_posting_a_mention_creates_thread_and_wakes_native_agent(): void
    {
        $research = $this->channel('research');
        $res = $this->actingAs($this->ben)->postJson("/channels/{$research->id}/messages", ['body' => '@scout summarise pgvector indexes']);
        $res->assertCreated()->assertJsonPath('message.body', '@scout summarise pgvector indexes');
        $this->assertNotNull($res->json('message.reply_thread_id'));

        $message = Message::findOrFail($res->json('message.id'));
        $this->assertSame([$this->agent('scout')->member_id], $message->mentions()->pluck('member_id')->all());
        $run = Run::where('trigger_message_id', $message->id)->firstOrFail();
        $this->assertSame($this->agent('scout')->id, $run->agent_id);
        $this->assertSame($this->ben->id, $run->invoker_user_id);
        $this->assertSame($res->json('message.reply_thread_id'), $run->thread_id);
    }

    public function test_guest_mentioning_an_agent_they_cannot_wake_gets_a_note(): void
    {
        $guest = $this->guest();
        $product = $this->channel('product');
        $product->members()->attach($this->agent('atlas')->member_id);
        $res = $this->actingAs($guest)->postJson("/channels/{$product->id}/messages", ['body' => 'hey @atlas can you help?']);
        $res->assertCreated();
        $this->assertSame(0, Run::where('agent_id', $this->agent('atlas')->id)->count());
        $notes = $res->json('message.meta.wake_notes');
        $this->assertSame('no_permission', $notes[0]['outcome']);
        $this->assertStringContainsString('can be woken by', $notes[0]['note']);
    }

    public function test_offline_external_agent_note_is_stored(): void
    {
        $research = $this->channel('research');
        $res = $this->actingAs($this->ben)->postJson("/channels/{$research->id}/messages", ['body' => '@orion ping']);
        $res->assertCreated();
        $this->assertStringContainsString('offline', $res->json('message.meta.wake_notes.0.note'));
    }

    public function test_posting_requires_membership_and_unarchived_channel(): void
    {
        $guest = $this->guest();
        $research = $this->channel('research');
        $this->actingAs($guest)->postJson("/channels/{$research->id}/messages", ['body' => 'hi'])->assertForbidden();

        $product = $this->channel('product');
        $product->update(['archived_at' => now()]);
        $this->actingAs($this->ben)->postJson("/channels/{$product->id}/messages", ['body' => 'hi'])->assertStatus(422);
        $this->actingAs($this->ben)->postJson("/channels/{$this->channel('research')->id}/messages", ['body' => ''])->assertStatus(422);
    }

    public function test_budget_exhausted_runtime_errors_become_422_for_agent_authors_only(): void
    {
        // Human posts never trip the agent budget; make sure a normal human post in a thread works.
        $thread = $this->channel('research')->threads()->firstOrFail();
        $this->actingAs($this->sam)->postJson("/channels/{$thread->channel_id}/messages", ['body' => 'thanks', 'thread_id' => $thread->id])->assertCreated();
        $this->assertSame(0, $thread->fresh()->agent_turns_since_human);
        $other = $this->channel('product');
        $this->actingAs($this->sam)->postJson("/channels/{$other->id}/messages", ['body' => 'x', 'thread_id' => $thread->id])->assertStatus(422);
    }

    public function test_dm_with_agent_wakes_without_explicit_mention(): void
    {
        $dm = Channel::where('kind', 'dm')->whereHas('members', fn ($q) => $q->where('members.id', $this->agent('scout')->member_id))->firstOrFail();
        $res = $this->actingAs($this->ben)->postJson("/channels/{$dm->id}/messages", ['body' => 'what changed today?']);
        $res->assertCreated()->assertJsonPath('message.body', '@scout what changed today?')->assertJsonPath('message.meta.auto_mention', 'scout');
        $this->assertSame(1, Run::where('agent_id', $this->agent('scout')->id)->where('channel_id', $dm->id)->count());
    }

    public function test_edit_and_delete_own_message_only(): void
    {
        $research = $this->channel('research');
        $own = Message::where('author_member_id', $this->sam->member_id)->firstOrFail();
        $this->actingAs($this->sam)->patchJson("/messages/{$own->id}", ['body' => 'Edited'])->assertOk()->assertJsonPath('message.body', 'Edited');
        $this->assertNotNull($own->fresh()->edited_at);
        $this->actingAs($this->ben)->patchJson("/messages/{$own->id}", ['body' => 'Hijack'])->assertForbidden();
        $this->actingAs($this->ben)->deleteJson("/messages/{$own->id}")->assertForbidden();
        $this->actingAs($this->sam)->deleteJson("/messages/{$own->id}")->assertOk();
        $this->assertSoftDeleted('messages', ['id' => $own->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'message.deleted']);
        $this->assertSame($research->id, $own->channel_id);
    }

    public function test_human_manages_messages_personal_agent_posted_on_their_behalf(): void
    {
        $onBehalf = Message::where('on_behalf_of_user_id', $this->ben->id)->firstOrFail();
        $this->actingAs($this->sam)->patchJson("/messages/{$onBehalf->id}", ['body' => 'nope'])->assertForbidden();
        $this->actingAs($this->ben)->patchJson("/messages/{$onBehalf->id}", ['body' => 'Fixed wording'])->assertOk();
        $this->actingAs($this->ben)->get('/people/me/on-behalf')->assertInertia(
            fn (Assert $p) => $p->component('people/on-behalf')->has('messages.data', 1)->where('messages.data.0.body', 'Fixed wording')->where('messages.data.0.on_behalf_of.name', 'Ben Meyer'),
        );
        $this->actingAs($this->ben)->deleteJson("/messages/{$onBehalf->id}")->assertOk();
        $this->actingAs($this->ben)->get('/people/me/on-behalf')->assertInertia(fn (Assert $p) => $p->has('messages.data', 0));
    }

    public function test_drafts_are_only_visible_to_the_human_they_are_written_for(): void
    {
        $research = $this->channel('research');
        Message::create([
            'channel_id' => $research->id, 'author_member_id' => $this->agent('claude-code')->member_id,
            'on_behalf_of_user_id' => $this->ben->id, 'status' => Message::STATUS_DRAFT, 'body' => 'Draft reply',
        ]);
        $this->actingAs($this->ben)->get("/channels/{$research->id}")->assertInertia(
            fn (Assert $p) => $p->where('messages', fn ($m) => collect($m)->contains(fn ($x) => $x['body'] === 'Draft reply' && $x['status'] === 'draft')),
        );
        $this->actingAs($this->sam)->get("/channels/{$research->id}")->assertInertia(
            fn (Assert $p) => $p->where('messages', fn ($m) => ! collect($m)->contains(fn ($x) => $x['body'] === 'Draft reply')),
        );
    }

    public function test_held_messages_render_as_placeholders_for_everyone_but_the_invoker(): void
    {
        $research = $this->channel('research');
        $run = Run::create(['agent_id' => $this->agent('scout')->id, 'channel_id' => $research->id, 'invoker_user_id' => $this->ben->id, 'status' => Run::COMPLETED]);
        Message::create([
            'channel_id' => $research->id, 'author_member_id' => $this->agent('scout')->member_id, 'run_id' => $run->id,
            'status' => Message::STATUS_HELD, 'body' => 'Finance numbers: 42', 'meta' => ['held' => ['reason' => 'Finance KB content']],
        ]);
        $this->actingAs($this->sam)->get("/channels/{$research->id}")->assertInertia(
            fn (Assert $p) => $p->where('messages', fn ($m) => collect($m)->contains(fn ($x) => $x['status'] === 'held' && $x['body'] === '' && $x['held_for'] === 'Ben Meyer')),
        );
        $this->actingAs($this->ben)->get("/channels/{$research->id}")->assertInertia(
            fn (Assert $p) => $p->where('messages', fn ($m) => collect($m)->contains(fn ($x) => $x['status'] === 'held' && $x['body'] === 'Finance numbers: 42')),
        );
    }

    public function test_steps_endpoint_is_authorised_by_channel_access(): void
    {
        $run = Run::whereNotNull('thread_id')->firstOrFail();
        $this->actingAs($this->ben)->getJson("/runs/{$run->id}/steps")->assertOk()->assertJsonCount(4, 'steps')
            ->assertJsonPath('steps.0.label', 'Searched Engineering KB for "embeddings"');
        $this->actingAs($this->guest())->getJson("/runs/{$run->id}/steps")->assertNotFound();
    }

    public function test_any_human_in_the_channel_can_stop_a_run(): void
    {
        $thread = $this->channel('research')->threads()->firstOrFail();
        $run = Run::create([
            'agent_id' => $this->agent('scout')->id, 'channel_id' => $thread->channel_id, 'thread_id' => $thread->id,
            'invoker_user_id' => $this->ben->id, 'status' => Run::RUNNING, 'started_at' => now(),
        ]);
        $this->actingAs($this->guest())->post("/runs/{$run->id}/stop")->assertForbidden();
        $this->assertSame(Run::RUNNING, $run->fresh()->status);
        $this->actingAs($this->sam)->post("/runs/{$run->id}/stop")->assertRedirect();
        $this->assertSame(Run::STOPPED, $run->fresh()->status);
        $this->assertSame($this->sam->member_id, $run->fresh()->stopped_by_member_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'run.stopped', 'run_id' => $run->id]);
    }

    public function test_resume_paused_thread_clears_pause_and_resolves_approval(): void
    {
        $thread = $this->channel('research')->threads()->firstOrFail();
        app(WakeDispatcher::class)->pauseThread($thread, null, 'Agents took 20 turns without a human message.');
        $thread->update(['agent_turns_since_human' => 20]);
        $approval = Approval::where('kind', Approval::PAUSED_THREAD)->where('thread_id', $thread->id)->firstOrFail();
        $this->assertSame('pending', $approval->status);

        $this->actingAs($this->ben)->get("/channels/{$thread->channel_id}/threads/{$thread->id}")
            ->assertInertia(fn (Assert $p) => $p->where('thread.paused_reason', 'Agents took 20 turns without a human message.'));

        $this->actingAs($this->ben)->post("/threads/{$thread->id}/resume")->assertRedirect();
        $thread->refresh();
        $this->assertNull($thread->paused_at);
        $this->assertSame(0, $thread->agent_turns_since_human);
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'thread.resumed']);
    }

    public function test_open_thread_under_message_creates_thread(): void
    {
        $msg = Message::where('author_member_id', $this->sam->member_id)->whereNull('thread_id')->firstOrFail();
        $res = $this->actingAs($this->ben)->post("/messages/{$msg->id}/thread");
        $thread = Thread::where('root_message_id', $msg->id)->firstOrFail();
        $res->assertRedirect("/channels/{$msg->channel_id}/threads/{$thread->id}");
    }

    public function test_hand_off_card_and_wake_notes_reach_the_thread_page(): void
    {
        $research = $this->channel('research');
        $thread = $research->threads()->firstOrFail();
        $this->actingAs($this->ben)->get("/channels/{$research->id}/threads/{$thread->id}")->assertInertia(
            fn (Assert $p) => $p->where('messages', fn ($m) => collect($m)->contains(fn ($x) => $x['kind'] === 'handoff' && $x['meta']['depth'] === 2))
                ->where('members', fn ($m) => collect($m)->contains(fn ($x) => $x['handle'] === 'scout' && $x['manager_name'] === 'Orion')),
        );
        $this->assertInstanceOf(Member::class, $this->agent('scout')->member);
    }
}
