<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpServerTool extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['input_schema' => 'array'];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(McpServer::class, 'mcp_server_id');
    }
}
