<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One agent working on one trigger, from wake to finish.
 *
 * @property int $id
 * @property int $agent_id
 * @property int|null $thread_id
 * @property int|null $channel_id
 * @property int|null $invoker_user_id
 * @property int $depth
 * @property string $status
 * @property int $actions_count
 * @property-read Agent $agent
 */
class Run extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const WAITING_APPROVAL = 'waiting_approval';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const STOPPED = 'stopped';

    public const BREACHED = 'breached';

    public const ACTIVE = [self::QUEUED, self::RUNNING, self::WAITING_APPROVAL];

    protected $guarded = [];

    protected $attributes = ['status' => 'queued', 'depth' => 0, 'steps_count' => 0, 'actions_count' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'cost_micros' => 0, 'cost_reported' => false];

    protected function casts(): array
    {
        return [
            'cost_reported' => 'boolean',
            'delivered_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function invoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invoker_user_id');
    }

    public function triggerMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'trigger_message_id');
    }

    public function delegatedBy(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'delegated_by_agent_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Run::class, 'parent_run_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(RunStep::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** "Worked for 2m · 6 steps" style summary for the folded run line. */
    public function toSummary(): array
    {
        $end = $this->finished_at ?? now();
        $seconds = $this->started_at ? (int) $this->started_at->diffInSeconds($end) : 0;

        return [
            'id' => $this->id,
            'agent_id' => $this->agent_id,
            'status' => $this->status,
            'steps_count' => $this->steps_count,
            'actions_count' => $this->actions_count,
            'duration_seconds' => $seconds,
            'cost_micros' => $this->cost_micros,
            'summary' => $this->summary,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
