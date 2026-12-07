<?php

namespace Tests\Feature\Knowledge;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\KnowledgeBase;
use App\Models\Message;
use App\Models\User;
use App\Services\Governance\Access;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Messaging\MessagePoster;

class ChannelShareGuardTest extends KnowledgeTestCase
{
    protected User $invoker;

    protected User $maya;

    protected Agent $ledger;

    protected Agent $atlas;

    protected Channel $channel;

    protected KnowledgeBase $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invoker = $this->human('Sam Rivera');
        $this->maya = $this->human('Maya Chen', User::MEMBER);
        $this->ledger = $this->agent('Ledger');
        $this->atlas = $this->agent('Atlas');
        $this->finance = $this->kb('Finance', ['allow_quoting' => true]);
        $this->grant($this->finance, $this->invoker, 'write');
        $this->grant($this->finance, $this->ledger, 'read');
        $this->channel = $this->channel('product', [$this->owner, $this->invoker, $this->maya, $this->ledger, $this->atlas]);
        $this->grant($this->finance, $this->owner, 'write');
    }

    protected function agentPost(array $options = [], $run = null): Message
    {
        return app(MessagePoster::class)->post($this->ledger->member, $this->channel, null, 'November inference came to [AMOUNT]', $options + ['run' => $run, 'wake' => false]);
    }

    public function test_message_without_kb_sources_goes_straight_through(): void
    {
        $this->assertSame(Message::STATUS_SENT, $this->agentPost()->status);
    }

    public function test_human_messages_are_never_held(): void
    {
        $m = app(MessagePoster::class)->post($this->invoker->member, $this->channel, null, 'hi', ['meta' => ['kb_sources' => [$this->finance->id]], 'wake' => false]);
        $this->assertSame(Message::STATUS_SENT, $m->status);
    }

    public function test_quoting_disabled_holds_the_message_for_the_owner(): void
    {
        $this->finance->update(['allow_quoting' => false]);
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);

        $this->assertSame(Message::STATUS_HELD, $message->status);
        $held = $message->meta['held'];
        $this->assertSame('quoting', $held['kind']);
        $this->assertStringContainsString('quote', $held['reason']);
        $approval = Approval::findOrFail($held['approval_id']);
        $this->assertSame(Approval::KB_SHARE, $approval->kind);
        $this->assertSame($this->owner->id, $approval->approver_user_id, 'quoting is the owner\'s call');
    }

    public function test_channel_member_without_access_holds_with_kb_share_approval_for_the_invoker(): void
    {
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);

        $this->assertSame(Message::STATUS_HELD, $message->status);
        $held = $message->meta['held'];
        $this->assertSame([$this->finance->id], $held['kb_ids']);
        $names = collect($held['members_without_access'])->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Maya Chen', 'Atlas'], $names);

        $approval = Approval::findOrFail($held['approval_id']);
        $this->assertSame($this->invoker->id, $approval->approver_user_id);
        $this->assertSame($message->id, $approval->payload['message_id']);
        $this->assertSame([$this->finance->id], $approval->payload['kb_ids']);
        $this->assertEqualsCanonicalizing([$this->maya->member_id, $this->atlas->member_id], $approval->payload['member_ids']);
    }

    public function test_run_steps_with_kb_ids_count_as_sources_automatically(): void
    {
        $this->grant($this->finance, $this->ledger, 'write');
        $svc = app(KnowledgeService::class);
        $svc->writeItem($this->invoker->member, $this->finance, 'Invoices', 'inference invoices november');
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $svc->search($this->ledger->member, null, 'inference invoices', 8, $run);

        $message = $this->agentPost([], $run); // no kb_sources meta
        $this->assertSame(Message::STATUS_HELD, $message->status);
        $this->assertSame([$this->finance->id], $message->meta['held']['kb_ids']);
    }

    public function test_everyone_with_access_means_no_hold(): void
    {
        $this->grant($this->finance, $this->maya);
        $this->grant($this->finance, $this->atlas);
        $this->assertSame(Message::STATUS_SENT, $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]])->status);
    }

    public function test_post_anyway_releases_the_message(): void
    {
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);
        $this->actingAs($this->invoker)
            ->post("/knowledge/held/{$message->id}/decide", ['decision' => 'post_anyway'])->assertRedirect();

        $message->refresh();
        $this->assertSame(Message::STATUS_SENT, $message->status);
        $this->assertSame('post_anyway', $message->meta['held']['resolved']);
        $this->assertNull(Access::kbAccess($this->maya->member, $this->finance), 'no grants created');
    }

    public function test_grant_creates_read_grants_when_the_decider_has_access_and_notifies_the_owner(): void
    {
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);

        $this->actingAs($this->invoker)
            ->post("/knowledge/held/{$message->id}/decide", ['decision' => 'grant'])->assertRedirect();

        $this->assertSame('read', Access::kbAccess($this->maya->member, $this->finance));
        $this->assertSame('read', Access::kbAccess($this->atlas->member, $this->finance));
        $this->assertSame(Message::STATUS_SENT, $message->fresh()->status);
        $this->assertSame(2, AuditLog::where('action', 'kb.grant')->where('subject_id', $this->finance->id)->count());
    }

    public function test_grant_only_covers_the_selected_members(): void
    {
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);
        $this->actingAs($this->invoker)->post("/knowledge/held/{$message->id}/decide", ['decision' => 'grant', 'member_ids' => [$this->maya->member_id]]);

        $this->assertSame('read', Access::kbAccess($this->maya->member, $this->finance));
        $this->assertNull(Access::kbAccess($this->atlas->member, $this->finance));
        $this->assertSame(Message::STATUS_SENT, $message->fresh()->status);
    }

    public function test_grant_is_refused_when_the_decider_lacks_access_to_the_kb(): void
    {
        // The run's invoker is Maya's colleague without Finance access.
        $outsider = $this->human('Olly Outsider');
        $this->channel->members()->attach($outsider->member_id);
        $run = $this->makeRun($this->ledger, $this->channel, $outsider);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);
        $this->assertSame(Message::STATUS_HELD, $message->status);

        $this->actingAs($outsider)->post("/knowledge/held/{$message->id}/decide", ['decision' => 'grant'])->assertForbidden();
        $this->assertNull(Access::kbAccess($this->maya->member, $this->finance));
        $this->assertSame(Message::STATUS_HELD, $message->fresh()->status);
        $this->assertTrue(Approval::find($message->meta['held']['approval_id'])->isPending());

        // Post anyway is still theirs to choose.
        $this->actingAs($outsider)->post("/knowledge/held/{$message->id}/decide", ['decision' => 'post_anyway'])->assertRedirect();
        $this->assertSame(Message::STATUS_SENT, $message->fresh()->status);
    }

    public function test_cancel_soft_deletes_the_message_and_posts_a_quiet_note(): void
    {
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);
        $this->actingAs($this->invoker)->post("/knowledge/held/{$message->id}/decide", ['decision' => 'cancel'])->assertRedirect();

        $this->assertSoftDeleted('messages', ['id' => $message->id]);
        $note = Message::where('channel_id', $this->channel->id)->where('kind', Message::KIND_SYSTEM)->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('cancelled', $note->body);
        $this->assertStringNotContainsString('Finance', $note->body);
    }

    public function test_only_the_invoker_or_owner_can_decide_and_quoting_is_owner_only(): void
    {
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $message = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run);
        $this->actingAs($this->maya)->post("/knowledge/held/{$message->id}/decide", ['decision' => 'post_anyway'])->assertForbidden();

        $this->finance->update(['allow_quoting' => false]);
        $run2 = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $m2 = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run2);
        $this->actingAs($this->invoker)->post("/knowledge/held/{$m2->id}/decide", ['decision' => 'post_anyway'])->assertForbidden();
        $this->actingAs($this->owner)->post("/knowledge/held/{$m2->id}/decide", ['decision' => 'post_anyway'])->assertRedirect();
        $this->assertSame(Message::STATUS_SENT, $m2->fresh()->status);
    }

    public function test_held_payload_is_redacted_for_people_who_cannot_decide(): void
    {
        $run = $this->makeRun($this->ledger, $this->channel, $this->invoker);
        $payload = $this->agentPost(['meta' => ['kb_sources' => [$this->finance->id]]], $run)->toPayload();

        $visible = \App\Services\Knowledge\ChannelShareGuard::redact($payload, $this->invoker);
        $this->assertNotSame('', $visible['body']);
        $hidden = \App\Services\Knowledge\ChannelShareGuard::redact($payload, $this->maya);
        $this->assertSame('', $hidden['body']);
        $this->assertTrue($hidden['meta']['held']['waiting']);
    }
}
