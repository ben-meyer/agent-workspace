<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Remote (HTTP) MCP server for native agents. Credentials are encrypted and never sent to a model. */
class McpServer extends Model
{
    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted', 'last_synced_at' => 'datetime'];
    }

    public function tools(): HasMany
    {
        return $this->hasMany(McpServerTool::class);
    }

    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class)->withTimestamps();
    }
}
