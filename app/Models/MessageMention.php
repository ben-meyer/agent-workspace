<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageMention extends Model
{
    protected $table = 'message_mentions';

    protected $guarded = [];

    public const WOKEN = 'woken';

    public const QUEUED_OFFLINE = 'queued_offline';

    public const NO_PERMISSION = 'no_permission';

    public const LIMIT = 'limit';

    public const HUMAN = 'human';

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }
}
