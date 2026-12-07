<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $channel_id
 * @property int|null $thread_id
 * @property int $author_member_id
 * @property int|null $on_behalf_of_user_id
 * @property int|null $run_id
 * @property string $kind
 * @property string $status
 * @property string $body
 * @property array|null $meta
 * @property-read Member $author
 */
class Message extends Model
{
    use SoftDeletes;

    public const KIND_TEXT = 'text';

    public const KIND_HANDOFF = 'handoff';

    public const KIND_RUN = 'run';

    public const KIND_SYSTEM = 'system';

    public const KIND_SUMMARY = 'summary';

    public const KIND_PROGRESS = 'progress';

    public const STATUS_SENT = 'sent';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_HELD = 'held';

    protected $guarded = [];

    protected $attributes = ['kind' => 'text', 'status' => 'sent', 'reply_count' => 0];

    protected function casts(): array
    {
        return ['meta' => 'array', 'edited_at' => 'datetime'];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /** The thread that hangs under this message, if any. */
    public function replies(): HasOne
    {
        return $this->hasOne(Thread::class, 'root_message_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'author_member_id');
    }

    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of_user_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    public function mentions(): HasMany
    {
        return $this->hasMany(MessageMention::class);
    }

    /** Payload broadcast over Reverb and returned to the UI / agent API. */
    public function toPayload(): array
    {
        $this->loadMissing(['author.agent.principal', 'onBehalfOf', 'run', 'replies']);

        return [
            'id' => $this->id,
            'channel_id' => $this->channel_id,
            'thread_id' => $this->thread_id,
            'kind' => $this->kind,
            'status' => $this->status,
            'body' => $this->body,
            'meta' => $this->meta ?? (object) [],
            'author' => $this->author->toCard(),
            'on_behalf_of' => $this->onBehalfOf ? ['id' => $this->onBehalfOf->id, 'name' => $this->onBehalfOf->name] : null,
            'run' => $this->run?->toSummary(),
            'reply_thread_id' => $this->replies?->id,
            'reply_count' => $this->reply_count,
            'edited_at' => $this->edited_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
