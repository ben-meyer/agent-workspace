<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentToolPolicy extends Model
{
    protected $table = 'agent_tool_policies';

    protected $guarded = [];

    public const ALLOW = 'allow';

    public const ASK = 'ask';

    public const DENY = 'deny';

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(McpServerTool::class, 'mcp_server_tool_id');
    }
}
