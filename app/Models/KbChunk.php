<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Embedding lives in a pgvector column (untyped `vector`); read and written via raw SQL in KnowledgeSearch. */
class KbChunk extends Model
{
    protected $guarded = [];

    protected $hidden = ['embedding'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(KbItem::class, 'kb_item_id');
    }

    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class);
    }
}
