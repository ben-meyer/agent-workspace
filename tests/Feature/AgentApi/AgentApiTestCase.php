<?php

namespace Tests\Feature\AgentApi;

use App\Jobs\RunNativeAgent;
use App\Models\Agent;
use App\Models\Channel;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\Thread;
use App\Models\User;
use App\Services\AgentApi\TokenIssuer;
use App\Services\Messaging\MessagePoster;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

abstract class AgentApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Member $ownerMember;

    protected Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['workspace.agent_api.poll_interval_ms' => 10]);
        $this->owner = $this->makeUser('Ben Meyer', 'ben@example.com', User::OWNER);
        $this->ownerMember = $this->owner->member;
        $this->channel = $this->makeChannel('research', [$this->ownerMember]);
    }

    protected function makeUser(string $name, string $email, string $role = User::MEMBER): User
    {
        $user = User::create(['name' => $name, 'email' => $email, 'password' => 'password', 'role' => $role, 'email_verified_at' => now()]);
        $user->ensureMember();

        return $user->refresh();
    }

    protected function makeAgent(string $handle, array $attrs = []): Agent
    {
        $member = Member::create(['kind' => Member::AGENT, 'handle' => $handle, 'name' => ucfirst($handle), 'avatar_color' => '#2F4B7C']);

        return Agent::create($attrs + [
            'member_id' => $member->id,
            'type' => Agent::EXTERNAL,
            'scope' => Agent::SCOPE_WORKSPACE,
            'manager_member_id' => $this->ownerMember->id,
            'role' => 'Tester',
            'wake_policy' => 'channel',
            'scopes' => Agent::ABILITIES,
            'monthly_run_limit' => 100,
            'monthly_post_limit' => 100,
            'monthly_cost_limit_micros' => 10_000_000,
        ])->load('member');
    }

    /** @param  list<Member>  $members */
    protected function makeChannel(string $name, array $members): Channel
    {
        $channel = Channel::create(['name' => $name, 'visibility' => 'open', 'created_by_member_id' => $this->ownerMember->id ?? null]);
        foreach ($members as $m) {
            $channel->members()->attach($m->id);
        }

        return $channel;
    }

    /** Plain bearer token for an agent. */
    protected function tokenFor(Agent $agent, ?array $abilities = null, ?string $clientLimit = null, ?CarbonInterface $expiresAt = null): string
    {
        return app(TokenIssuer::class)->issue($agent, 'test', $abilities ?? Agent::ABILITIES, $expiresAt, $clientLimit)['token'];
    }

    protected function api(string $token, ?string $client = null): static
    {
        $this->withToken($token);
        if ($client) {
            $this->withHeader('X-Workspace-Client', $client);
        }

        return $this;
    }

    /** A human posts into a channel (wakes whoever they @mention). */
    protected function humanPost(string $body, ?Channel $channel = null, ?Thread $thread = null, ?User $by = null): Message
    {
        $by ??= $this->owner;

        return app(MessagePoster::class)->post($by->member, $channel ?? $this->channel, $thread, $body);
    }

    protected function runFor(Agent $agent, string $status = Run::RUNNING, array $attrs = []): Run
    {
        $root = $this->humanPost("@{$agent->member->handle} start");
        $thread = Thread::firstOrCreate(['root_message_id' => $root->id], ['channel_id' => $this->channel->id, 'last_activity_at' => now()]);

        return Run::create($attrs + [
            'agent_id' => $agent->id, 'channel_id' => $this->channel->id, 'thread_id' => $thread->id,
            'trigger_message_id' => $root->id, 'invoker_user_id' => $this->owner->id, 'status' => $status,
            'brief' => $root->body, 'started_at' => $status === Run::RUNNING ? now() : null,
        ]);
    }

    protected function assertNativeStarted(): void
    {
        Queue::assertPushed(RunNativeAgent::class);
    }
}
