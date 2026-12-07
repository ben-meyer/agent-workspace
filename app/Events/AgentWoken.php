<?php

namespace App\Events;

use App\Models\Run;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Delivered to a connected external agent (agent API SSE stream / private agent channel). */
class AgentWoken implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Run $run) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('agent.'.$this->run->agent_id)];
    }

    public function broadcastAs(): string
    {
        return 'agent.woken';
    }

    public function broadcastWith(): array
    {
        return ['run_id' => $this->run->id, 'thread_id' => $this->run->thread_id, 'channel_id' => $this->run->channel_id];
    }
}
