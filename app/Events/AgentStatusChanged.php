<?php

namespace App\Events;

use App\Models\Agent;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class AgentStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Agent $agent) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('workspace')];
    }

    public function broadcastAs(): string
    {
        return 'agent.status';
    }

    public function broadcastWith(): array
    {
        return ['agent_id' => $this->agent->id, 'member_id' => $this->agent->member_id, 'status' => $this->agent->status, 'reachability' => $this->agent->reachability()];
    }
}
