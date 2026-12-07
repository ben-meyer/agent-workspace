<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class AgentsTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected User $member;

    protected User $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = $this->human('Ben Meyer', User::OWNER);
        $this->member = $this->human('Sam Rivera', User::MEMBER);
        $this->guest = $this->human('Gus Guest', User::GUEST);
    }

    protected function human(string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name, 'role' => $role]);
        $user->ensureMember();

        return $user->refresh();
    }

    protected function agent(string $handle, array $attrs = []): Agent
    {
        $member = Member::create(['kind' => Member::AGENT, 'handle' => $handle, 'name' => ucfirst($handle), 'avatar_color' => '#2F4B7C']);

        return Agent::create($attrs + [
            'member_id' => $member->id,
            'type' => Agent::EXTERNAL,
            'scope' => Agent::SCOPE_WORKSPACE,
            'manager_member_id' => $this->owner->member_id,
            'status' => 'idle',
            'wake_policy' => 'named',
            'scopes' => Agent::ABILITIES,
            'monthly_run_limit' => 100,
            'monthly_post_limit' => 100,
        ]);
    }

    protected function personalAgent(User $principal, string $handle): Agent
    {
        return $this->agent($handle, [
            'scope' => Agent::SCOPE_PERSONAL,
            'principal_user_id' => $principal->id,
            'manager_member_id' => $principal->member_id,
            'wake_policy' => 'principal',
            'scopes' => ['read', 'post'],
        ]);
    }

    protected function channel(string $name, array $members, string $visibility = 'open'): Channel
    {
        $channel = Channel::create(['name' => $name, 'visibility' => $visibility, 'created_by_member_id' => $this->owner->member_id]);
        $channel->members()->attach(collect($members)->map(fn ($m) => $m instanceof User ? $m->member_id : $m->member_id ?? $m->id)->all());

        return $channel;
    }
}
