<?php

namespace Tests\Feature\Collaboration;

use App\Jobs\RunNativeAgent;
use App\Models\Agent;
use App\Models\Channel;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

abstract class CollaborationTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $ben;

    protected User $sam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Native agent execution belongs to another slice; here we only assert that the Run is created and delivered.
        Bus::fake([RunNativeAgent::class]);
        $this->seed(DatabaseSeeder::class);
        $this->ben = User::where('email', 'ben@example.com')->firstOrFail();
        $this->sam = User::where('email', 'sam@example.com')->firstOrFail();
    }

    protected function channel(string $name): Channel
    {
        return Channel::where('name', $name)->firstOrFail();
    }

    protected function agent(string $handle): Agent
    {
        return Member::where('handle', $handle)->firstOrFail()->agent;
    }

    /** A guest invited to #product only. */
    protected function guest(array $channels = ['product']): User
    {
        $guest = User::create(['name' => 'Gina Guest', 'email' => 'gina@example.com', 'password' => 'password', 'role' => User::GUEST]);
        $guest->forceFill(['email_verified_at' => now()])->save();
        $member = $guest->ensureMember();
        foreach ($channels as $name) {
            $this->channel($name)->members()->attach($member->id);
        }

        return $guest;
    }
}
