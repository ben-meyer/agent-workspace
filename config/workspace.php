<?php

return [
    // Agent API long-poll / SSE behaviour (see App\Services\AgentApi\WakeFeed).
    'agent_api' => [
        'poll_interval_ms' => (int) env('AGENT_API_POLL_INTERVAL_MS', 500),
        'wait_max_seconds' => (int) env('AGENT_API_WAIT_MAX_SECONDS', 55),
        'mcp_wait_max_seconds' => (int) env('AGENT_API_MCP_WAIT_MAX_SECONDS', 20),
        'stream_max_seconds' => (float) env('AGENT_API_STREAM_MAX_SECONDS', 300),
        'heartbeat_seconds' => (float) env('AGENT_API_HEARTBEAT_SECONDS', 15),
        'reachable_grace_seconds' => (int) env('AGENT_API_REACHABLE_GRACE_SECONDS', 30),
        'token_ttl_days' => (int) env('AGENT_TOKEN_TTL_DAYS', 30),
    ],

    // Nightly encrypted backups (php artisan workspace:backup).
    'backup' => [
        'passphrase' => env('BACKUP_PASSPHRASE'),
        'destination' => env('BACKUP_DESTINATION'),
        'time' => env('BACKUP_TIME', '02:30'),
    ],
];
