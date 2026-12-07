<?php

namespace Tests\Feature\Knowledge;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\KbGrant;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Run;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

abstract class KnowledgeTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        // Offline: deterministic local embedder, no network.
        config(['knowledge.embeddings.driver' => 'local']);
        Storage::fake('local');
        $this->withoutVite();
        // The wake dispatcher would try to run native agents; these tests don't need it.
        $this->owner = $this->human('Ben Meyer', User::OWNER);
    }

    protected function human(string $name, string $role = User::MEMBER): User
    {
        $user = User::factory()->create(['name' => $name, 'role' => $role]);
        $user->ensureMember();

        return $user;
    }

    protected function agent(string $name, string $type = Agent::EXTERNAL, array $attrs = []): Agent
    {
        $member = Member::create(['kind' => Member::AGENT, 'handle' => strtolower($name), 'name' => $name, 'avatar_color' => '#2F4B7C']);

        return Agent::create(array_merge([
            'member_id' => $member->id, 'type' => $type, 'scope' => Agent::SCOPE_WORKSPACE, 'status' => 'idle',
            'wake_policy' => 'channel', 'scopes' => Agent::ABILITIES,
            'monthly_run_limit' => 100, 'monthly_post_limit' => 100, 'monthly_cost_limit_micros' => 10_000_000,
        ], $attrs));
    }

    protected function kb(string $name, array $attrs = []): KnowledgeBase
    {
        return KnowledgeBase::create(array_merge(['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'allow_quoting' => true], $attrs));
    }

    protected function grant(KnowledgeBase $kb, Member|User|Agent $who, string $access = 'read'): KbGrant
    {
        $memberId = match (true) {
            $who instanceof User => $who->member_id,
            $who instanceof Agent => $who->member_id,
            default => $who->id,
        };

        return KbGrant::updateOrCreate(['knowledge_base_id' => $kb->id, 'member_id' => $memberId], ['access' => $access, 'granted_by_user_id' => $this->owner->id]);
    }

    protected function channel(string $name, array $members): Channel
    {
        $channel = Channel::create(['name' => $name, 'visibility' => 'open']);
        foreach ($members as $m) {
            $channel->members()->attach($m instanceof Member ? $m->id : ($m instanceof Agent ? $m->member_id : $m->member_id));
        }

        return $channel;
    }

    protected function makeRun(Agent $agent, Channel $channel, ?User $invoker = null): Run
    {
        return Run::create([
            'agent_id' => $agent->id, 'channel_id' => $channel->id, 'invoker_user_id' => ($invoker ?? $this->owner)->id,
            'status' => Run::RUNNING, 'brief' => 'test', 'depth' => 1, 'started_at' => now(),
        ]);
    }
}
