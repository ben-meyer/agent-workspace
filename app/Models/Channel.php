<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $kind
 * @property string $visibility
 */
class Channel extends Model
{
    public const KIND_CHANNEL = 'channel';

    public const KIND_DM = 'dm';

    protected $guarded = [];

    protected $attributes = ['kind' => 'channel', 'visibility' => 'open'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'channel_members')->withPivot('last_read_at')->withTimestamps();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function threads(): HasMany
    {
        return $this->hasMany(Thread::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by_member_id');
    }

    public function hasMember(Member|int $member): bool
    {
        $id = $member instanceof Member ? $member->id : $member;

        return $this->members()->where('members.id', $id)->exists();
    }

    /** Channels a member belongs to. */
    public function scopeForMember(Builder $q, Member|int $member): Builder
    {
        $id = $member instanceof Member ? $member->id : $member;

        return $q->whereHas('members', fn ($m) => $m->where('members.id', $id));
    }

    public function isDm(): bool
    {
        return $this->kind === self::KIND_DM;
    }
}
