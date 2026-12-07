<?php

namespace Tests\Feature\Collaboration;

use App\Models\Channel;
use App\Models\Member;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

class ChannelsTest extends CollaborationTestCase
{
    public function test_home_redirects_to_first_channel_or_shows_empty_state(): void
    {
        $this->actingAs($this->ben)->get('/home')->assertRedirect('/channels/'.$this->channel('home')->id);

        $lonely = User::create(['name' => 'Lo Nely', 'email' => 'lo@example.com', 'password' => 'password', 'role' => 'member']);
        $lonely->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($lonely)->get('/home')->assertInertia(fn (Assert $p) => $p->component('home')->where('can_create', true));
    }

    public function test_create_channel_and_creator_becomes_member(): void
    {
        $this->actingAs($this->sam)->post('/channels', ['name' => 'Design Chat', 'topic' => 'Pixels', 'visibility' => 'open'])
            ->assertRedirect();
        $channel = Channel::where('name', 'design-chat')->firstOrFail();
        $this->assertTrue($channel->hasMember($this->sam->member));
        $this->assertDatabaseHas('audit_logs', ['action' => 'channel.created']);
    }

    public function test_guests_cannot_create_channels(): void
    {
        $this->actingAs($this->guest())->post('/channels', ['name' => 'x', 'visibility' => 'open'])->assertForbidden();
    }

    public function test_guests_only_see_channels_they_were_invited_to(): void
    {
        $guest = $this->guest();
        $this->actingAs($guest)->get('/channels')->assertInertia(
            fn (Assert $p) => $p->component('channels/index')->has('channels', 1)->where('channels.0.name', 'product'),
        );
        $this->actingAs($guest)->get('/channels/'.$this->channel('product')->id)->assertOk();
        // #research is open but guests cannot see it unless invited.
        $this->actingAs($guest)->get('/channels/'.$this->channel('research')->id)->assertNotFound();
        $this->actingAs($guest)->post('/channels/'.$this->channel('research')->id.'/join')->assertForbidden();
    }

    public function test_private_channel_hidden_from_non_members(): void
    {
        $this->actingAs($this->sam)->get('/channels/'.$this->channel('home')->id)->assertNotFound();
        $this->actingAs($this->ben)->get('/channels/'.$this->channel('home')->id)->assertOk();
    }

    public function test_open_channel_join_and_leave(): void
    {
        $channel = Channel::create(['name' => 'lounge', 'visibility' => 'open', 'created_by_member_id' => $this->ben->member_id]);
        $this->actingAs($this->sam)->post("/channels/{$channel->id}/join")->assertRedirect();
        $this->assertTrue($channel->hasMember($this->sam->member));
        $this->actingAs($this->sam)->post("/channels/{$channel->id}/leave")->assertRedirect('/channels');
        $this->assertFalse($channel->fresh()->hasMember($this->sam->member));
    }

    public function test_show_marks_channel_read_and_exposes_thread_props(): void
    {
        $research = $this->channel('research');
        $this->assertNull($research->members()->where('members.id', $this->ben->member_id)->first()->pivot->last_read_at);
        $this->actingAs($this->ben)->get("/channels/{$research->id}")->assertInertia(
            fn (Assert $p) => $p->component('channels/show')->where('channel.name', 'research')->has('members', 6)->has('messages')->where('thread', null),
        );
        $this->assertNotNull($research->members()->where('members.id', $this->ben->member_id)->first()->pivot->last_read_at);
    }

    public function test_thread_page_includes_root_replies_and_focus_run(): void
    {
        $research = $this->channel('research');
        $thread = $research->threads()->firstOrFail();
        $this->actingAs($this->ben)->get("/channels/{$research->id}/threads/{$thread->id}")->assertInertia(
            fn (Assert $p) => $p->component('channels/show')->where('thread.id', $thread->id)
                ->has('messages', 4)->where('focus_run.agent.handle', 'scout')->where('focus_run.actions_limit', 50)
                ->where('focus_run.runs_on', 'Workspace (native)')->where('focus_run.loop.depth_limit', 4),
        );
        $other = $this->channel('product');
        $this->actingAs($this->ben)->get("/channels/{$other->id}/threads/{$thread->id}")->assertNotFound();
    }

    public function test_agents_must_be_added_explicitly_by_members_not_guests(): void
    {
        $product = $this->channel('product');
        $atlas = $this->agent('atlas');
        $this->actingAs($this->sam)->post("/channels/{$product->id}/members", ['member_id' => $atlas->member_id])->assertRedirect();
        $this->assertTrue($product->fresh()->hasMember($atlas->member));

        $guest = $this->guest();
        $scout = $this->agent('scout');
        $this->actingAs($guest)->post("/channels/{$product->id}/members", ['member_id' => $this->agent('claude-code')->member_id])->assertForbidden();
        // Someone else's personal agent cannot be added by a non-principal member.
        $this->actingAs($this->sam)->post("/channels/{$product->id}/members", ['member_id' => $this->agent('claude-code')->member_id])->assertForbidden();
        $this->assertFalse($product->fresh()->hasMember($this->agent('claude-code')->member));
        $this->assertTrue($product->fresh()->hasMember($scout->member));
    }

    public function test_only_owner_or_creator_removes_others_and_archives(): void
    {
        $product = $this->channel('product');
        $scout = $this->agent('scout');
        $this->actingAs($this->sam)->delete("/channels/{$product->id}/members/{$scout->member_id}")->assertForbidden();
        $this->actingAs($this->ben)->delete("/channels/{$product->id}/members/{$scout->member_id}")->assertRedirect();
        $this->assertFalse($product->fresh()->hasMember($scout->member));

        $this->actingAs($this->sam)->post("/channels/{$product->id}/archive")->assertForbidden();
        $this->actingAs($this->ben)->post("/channels/{$product->id}/archive")->assertRedirect('/channels');
        $this->assertNotNull($product->fresh()->archived_at);
    }

    public function test_dm_find_or_create(): void
    {
        $atlas = $this->agent('atlas');
        $first = $this->actingAs($this->sam)->post('/dms', ['member_id' => $atlas->member_id]);
        $dm = Channel::where('kind', 'dm')->whereHas('members', fn ($q) => $q->where('members.id', $atlas->member_id))->firstOrFail();
        $first->assertRedirect("/channels/{$dm->id}");
        $this->actingAs($this->sam)->post('/dms', ['member_id' => $atlas->member_id])->assertRedirect("/channels/{$dm->id}");
        $this->assertSame(2, $dm->members()->count());
        $this->assertSame(1, Channel::where('kind', 'dm')->whereHas('members', fn ($q) => $q->where('members.id', $atlas->member_id))->count());

        // Existing seeded DM between Ben and Orion is found, not duplicated.
        $orion = Member::where('handle', 'orion')->first();
        $before = Channel::where('kind', 'dm')->count();
        $this->actingAs($this->ben)->post('/dms', ['member_id' => $orion->id])->assertRedirect();
        $this->assertSame($before, Channel::where('kind', 'dm')->count());
        $this->actingAs($this->ben)->post('/dms', ['member_id' => $this->ben->member_id])->assertStatus(422);
    }

    public function test_guest_dm_limited_to_shared_channels(): void
    {
        $guest = $this->guest();
        $this->actingAs($guest)->post('/dms', ['member_id' => $this->sam->member_id])->assertRedirect(); // shares #product
        $this->actingAs($guest)->post('/dms', ['member_id' => $this->agent('atlas')->member_id])->assertForbidden();
    }
}
