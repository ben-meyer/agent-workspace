<?php

use App\Http\Middleware\AgentApi\AuthenticateAgentToken;
use App\Http\Middleware\AgentApi\ForceMcpClient;
use App\Mcp\Servers\WorkspaceServer;
use Laravel\Mcp\Facades\Mcp;

// The workspace MCP server (streamable HTTP): claude mcp add --transport http workspace https://<host>/mcp --header "Authorization: Bearer <token>"
// Authenticated with the same Sanctum agent tokens as the JSON agent API; the client is always "mcp".
Mcp::web('/mcp', WorkspaceServer::class)->middleware([ForceMcpClient::class, AuthenticateAgentToken::class]);
