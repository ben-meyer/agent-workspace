<?php

namespace App\Events;

use App\Models\Run;
use App\Models\RunStep;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class RunUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Run $run, public ?RunStep $step = null) {}

    public function broadcastOn(): array
    {
        return $this->run->channel_id ? [new PrivateChannel('channel.'.$this->run->channel_id)] : [];
    }

    public function broadcastAs(): string
    {
        return 'run.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'run' => $this->run->toSummary() + ['thread_id' => $this->run->thread_id],
            'step' => $this->step ? ['id' => $this->step->id, 'kind' => $this->step->kind, 'label' => $this->step->label, 'status' => $this->step->status, 'created_at' => $this->step->created_at?->toIso8601String()] : null,
        ];
    }
}
