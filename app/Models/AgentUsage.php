<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentUsage extends Model
{
    protected $table = 'agent_usage';

    protected $guarded = [];

    protected $attributes = ['runs' => 0, 'posts' => 0, 'tokens' => 0, 'cost_micros' => 0, 'warned_80' => false];

    protected function casts(): array
    {
        return ['warned_80' => 'boolean'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
