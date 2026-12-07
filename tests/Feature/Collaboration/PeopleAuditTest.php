<?php

namespace Tests\Feature\Collaboration;

use App\Mail\InvitationMail;
use App\Models\Agent;
use App\Models\Channel;
use App\Models\Invitation;
use App\Models\Member;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\NewSignInNotification;
use App\Services\Collaboration\WebPushSender;
use App\Services\Governance\Audit;
use App\Services\Governance\PushSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

class PeopleAuditTest extends CollaborationTestCase
{
    private function invite(array $data, ?User $as = null): ?string
    {
        Mail::fake();
        $this->actingAs($as ?? $this->ben)->post('/people/invitations', $data)->assertSessionHasNoErrors();
        $url = null;
        Mail::assertSent(InvitationMail::class, function (InvitationMail $m) use (&$url) {
            $url = $m->url;

            return true;
        });

        return $url ? basename($url) : null;
    }

    public function test_owner_invites_member_and_accept_flow_creates_user_and_logs_in(): void
    {
        $token = $this->invite(['email' => 'new@example.com', 'role' => 'member']);
        $this->assertNotNull($token);
        $invitation = Invitation::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertEqualsWithDelta(7, now()->diffInDays($invitation->expires_at, true), 0.1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invitation.created']);

        $this->app['auth']->forgetGuards();
        $this->get("/invite/{$token}")->assertInertia(
            fn (Assert $p) => $p->component('public/invite')->where('state', 'ok')->where('invitation.inviter', 'Ben Meyer')->where('invitation.role', 'member'),
        );

        $res = $this->post("/invite/{$token}", ['name' => 'Nia New', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);
        $res->assertRedirect('/settings/security');
        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame('member', $user->role);
        $this->assertNotNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($this->channel('research')->hasMember($user->member));
        $this->assertFalse($this->channel('home')->hasMember($user->member)); // private
        $this->assertNotNull($invitation->fresh()->accepted_at);
    }

    public function test_invitation_is_single_use_and_expires(): void
    {
        $token = $this->invite(['email' => 'once@example.com', 'role' => 'member']);
        $payload = ['name' => 'Once', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'];
        $this->app['auth']->forgetGuards();
        $this->post("/invite/{$token}", $payload)->assertRedirect('/settings/security');
        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $before = User::count();
        $this->post("/invite/{$token}", $payload)->assertRedirect("/invite/{$token}");
        $this->assertSame($before, User::count());
        $this->get("/invite/{$token}")->assertInertia(fn (Assert $p) => $p->where('state', 'used'));

        $token2 = $this->invite(['email' => 'late@example.com', 'role' => 'member']);
        Invitation::where('email', 'late@example.com')->update(['expires_at' => now()->subMinute()]);
        $this->app['auth']->forgetGuards();
        $this->get("/invite/{$token2}")->assertInertia(fn (Assert $p) => $p->where('state', 'expired'));
        $this->post("/invite/{$token2}", $payload)->assertRedirect();
        $this->assertDatabaseMissing('users', ['email' => 'late@example.com']);
        $this->get('/invite/not-a-real-token')->assertInertia(fn (Assert $p) => $p->where('state', 'invalid'));
    }

    public function test_guest_invitation_joins_only_listed_channels(): void
    {
        $product = $this->channel('product');
        $token = $this->invite(['email' => 'g@example.com', 'role' => 'guest', 'channel_ids' => [$product->id]]);
        $this->app['auth']->forgetGuards();
        $this->post("/invite/{$token}", ['name' => 'Gus', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);
        $guest = User::where('email', 'g@example.com')->firstOrFail();
        $this->assertSame('guest', $guest->role);
        $this->assertSame(['product'], $guest->member->channels()->pluck('name')->all());
    }

    public function test_guest_invites_require_channels_and_members_can_only_invite_guests_to_their_channels(): void
    {
        Mail::fake();
        $this->actingAs($this->ben)->post('/people/invitations', ['email' => 'x@example.com', 'role' => 'guest'])->assertSessionHasErrors('channel_ids');

        $product = $this->channel('product');
        $home = $this->channel('home');
        $this->actingAs($this->sam)->post('/people/invitations', ['email' => 'y@example.com', 'role' => 'member'])->assertSessionHasErrors('role');
        $this->actingAs($this->sam)->post('/people/invitations', ['email' => 'y@example.com', 'role' => 'guest', 'channel_ids' => [$home->id]])->assertForbidden();
        $this->actingAs($this->sam)->post('/people/invitations', ['email' => 'y@example.com', 'role' => 'guest', 'channel_ids' => [$product->id]])->assertSessionHasNoErrors();
        Mail::assertSent(InvitationMail::class, 1);
        $this->actingAs($this->guest())->post('/people/invitations', ['email' => 'z@example.com', 'role' => 'guest', 'channel_ids' => [$product->id]])->assertForbidden();
        $this->actingAs($this->ben)->post('/people/invitations', ['email' => 'sam@example.com', 'role' => 'member'])->assertSessionHasErrors('email');
    }

    public function test_people_page_and_role_changes_are_owner_only(): void
    {
        $this->actingAs($this->sam)->get('/people')->assertOk()->assertInertia(fn (Assert $p) => $p->component('people/index')->where('can_manage', false)->has('people', 2));
        $this->actingAs($this->guest())->get('/people')->assertForbidden();
        $this->actingAs($this->sam)->patch("/people/{$this->sam->id}", ['role' => 'guest'])->assertForbidden();
        $this->actingAs($this->ben)->patch("/people/{$this->sam->id}", ['can_build_agents' => true])->assertRedirect();
        $this->assertTrue($this->sam->fresh()->can_build_agents);
        $this->actingAs($this->ben)->patch("/people/{$this->sam->id}", ['role' => 'guest'])->assertRedirect();
        $this->assertSame('guest', $this->sam->fresh()->role);
        $this->assertFalse($this->sam->fresh()->can_build_agents);
        $this->actingAs($this->ben)->patch("/people/{$this->ben->id}", ['role' => 'guest'])->assertStatus(422);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.updated']);
    }

    public function test_removing_a_person_ends_sessions_tokens_and_access(): void
    {
        $personal = Agent::create([
            'member_id' => Member::create(['kind' => 'agent', 'handle' => 'sams-bot', 'name' => "Sam's bot"])->id,
            'type' => 'external', 'scope' => 'personal', 'principal_user_id' => $this->sam->id,
        ]);
        $personal->createToken('cli');
        $this->assertSame(1, $personal->tokens()->count());
        DB::table('sessions')->insert(['id' => 'abc123', 'user_id' => $this->sam->id, 'ip_address' => '1.1.1.1', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($this->sam)->delete("/people/{$this->sam->id}")->assertForbidden();
        $this->actingAs($this->ben)->delete("/people/{$this->ben->id}")->assertStatus(422);
        $this->actingAs($this->ben)->delete("/people/{$this->sam->id}")->assertRedirect();

        $this->assertNotNull($this->sam->fresh()->removed_at);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->sam->id)->count());
        $this->assertSame(0, $personal->tokens()->count());
        $this->assertSame(0, DB::table('channel_members')->where('member_id', $this->sam->member_id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.removed']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->sam->fresh())->get('/home')->assertRedirect('/login');
        $this->actingAs($this->ben)->get('/people')->assertInertia(fn (Assert $p) => $p->has('people', 1));
    }

    public function test_audit_page_is_owner_only_and_filterable(): void
    {
        $this->actingAs($this->sam)->get('/audit')->assertForbidden();
        $this->actingAs($this->guest())->get('/audit')->assertForbidden();

        $scout = $this->agent('scout');
        Audit::record('kb.read', ['actor' => $scout, 'inputs' => ['kb' => 'Engineering'], 'cost_micros' => 1200]);
        Audit::record('kb.read', ['actor' => $this->agent('orion'), 'inputs' => ['kb' => 'Finance']]);
        Audit::record('channel.created', ['actor' => $this->sam]);

        $this->actingAs($this->ben)->get('/audit')->assertOk()->assertInertia(
            fn (Assert $p) => $p->component('audit/index')->has('logs.data')->has('agents')->has('actions'),
        );
        $this->actingAs($this->ben)->get('/audit?agent='.$scout->id)->assertInertia(
            fn (Assert $p) => $p->has('logs.data', 1)->where('logs.data.0.agent', 'Scout')->where('logs.data.0.cost_micros', 1200),
        );
        $this->actingAs($this->ben)->get('/audit?action=channel.created')->assertInertia(fn (Assert $p) => $p->has('logs.data', 1)->where('logs.data.0.actor.name', 'Sam Rivera'));
        $this->actingAs($this->ben)->get('/audit?member='.$this->sam->member_id)->assertInertia(fn (Assert $p) => $p->has('logs.data', 1));
        $this->actingAs($this->ben)->get('/audit?from='.now()->addDay()->toDateString())->assertInertia(fn (Assert $p) => $p->has('logs.data', 0));
        $this->actingAs($this->ben)->get('/audit?from='.now()->toDateString().'&to='.now()->toDateString().'&action=kb.read')->assertInertia(fn (Assert $p) => $p->has('logs.data', 2));
    }

    public function test_push_subscription_endpoints_and_sender_binding(): void
    {
        config(['services.webpush.public_key' => 'pubkey']);
        $this->actingAs($this->ben)->getJson('/push-subscriptions/key')->assertOk()->assertJsonPath('public_key', 'pubkey');
        $sub = ['endpoint' => 'https://push.example.com/abc', 'keys' => ['p256dh' => 'p', 'auth' => 'a']];
        $this->actingAs($this->ben)->postJson('/push-subscriptions', $sub)->assertCreated();
        $this->actingAs($this->ben)->postJson('/push-subscriptions', $sub)->assertCreated();
        $this->assertSame(1, PushSubscription::where('user_id', $this->ben->id)->count());
        $this->actingAs($this->ben)->postJson('/push-subscriptions', ['endpoint' => 'nope'])->assertStatus(422);
        $this->actingAs($this->ben)->deleteJson('/push-subscriptions', ['endpoint' => $sub['endpoint']])->assertOk();
        $this->assertSame(0, PushSubscription::count());

        $this->assertInstanceOf(WebPushSender::class, app(PushSender::class));
    }

    public function test_web_push_sender_is_a_noop_without_keys(): void
    {
        config(['services.webpush.public_key' => null, 'services.webpush.private_key' => null]);
        PushSubscription::create(['user_id' => $this->ben->id, 'endpoint' => 'https://push.example.com/x', 'public_key' => 'p', 'auth_token' => 'a']);
        $sender = new WebPushSender;
        $this->assertFalse($sender->isConfigured());
        $sender->send($this->ben, '1 approval waiting');
        $this->assertSame(1, PushSubscription::count());
    }

    public function test_login_alert_only_when_ip_changes(): void
    {
        Notification::fake();
        $login = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => 'ben@example.com', 'password' => 'password']);

        $login('10.0.0.1')->assertRedirect();
        $this->assertSame('10.0.0.1', $this->ben->fresh()->last_login_ip);
        $this->assertNotNull($this->ben->fresh()->last_login_at);
        Notification::assertNothingSent();

        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $login('10.0.0.1');
        Notification::assertNothingSent();

        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $login('10.0.0.2');
        Notification::assertSentTo($this->ben, NewSignInNotification::class, fn ($n) => $n->ip === '10.0.0.2');
    }

    public function test_vapid_command_prints_keys(): void
    {
        $this->artisan('workspace:vapid')->expectsOutputToContain('VAPID_PUBLIC_KEY=')->assertSuccessful();
        $this->assertInstanceOf(Channel::class, $this->channel('research'));
    }
}
