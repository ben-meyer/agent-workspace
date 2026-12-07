<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentUsage extends Model
{
    protected $table = 'agent_usage';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['warned_80' => 'boolean'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
