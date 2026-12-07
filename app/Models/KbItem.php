<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KbItem extends Model
{
    protected $guarded = [];

    protected $attributes = ['index_status' => 'pending', 'size' => 0];

    protected function casts(): array
    {
        return ['indexed_at' => 'datetime'];
    }

    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(KbChunk::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by_member_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'updated_by_member_id');
    }
}
