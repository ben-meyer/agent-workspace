<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property bool $allow_quoting
 * @property int|null $memory_agent_id
 */
class KnowledgeBase extends Model
{
    protected $guarded = [];

    protected $attributes = ['allow_quoting' => false];

    protected function casts(): array
    {
        return ['allow_quoting' => 'boolean'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(KbItem::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(KbChunk::class);
    }

    public function grants(): HasMany
    {
        return $this->hasMany(KbGrant::class);
    }

    public function memoryAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'memory_agent_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by_member_id');
    }

    public function isMemory(): bool
    {
        return $this->memory_agent_id !== null;
    }
}
