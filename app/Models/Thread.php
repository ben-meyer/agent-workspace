<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A conversation under a message (root_message_id) or a doc (subject). Where agents are woken
 * and where work is handed off. Side threads hold long agent-to-agent exchanges.
 *
 * @property int $id
 * @property int $channel_id
 * @property int|null $root_message_id
 * @property int $agent_turns_since_human
 * @property Carbon|null $paused_at
 */
class Thread extends Model
{
    protected $guarded = [];

    protected $attributes = ['agent_turns_since_human' => 0, 'is_side_thread' => false];

    protected function casts(): array
    {
        return [
            'is_side_thread' => 'boolean',
            'paused_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function rootMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'root_message_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'parent_thread_id');
    }

    public function sideThreads(): HasMany
    {
        return $this->hasMany(Thread::class, 'parent_thread_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }
}
