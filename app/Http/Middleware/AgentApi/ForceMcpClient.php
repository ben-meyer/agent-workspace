<?php

namespace App\Http\Middleware\AgentApi;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Requests to the MCP server are always the "mcp" client, whatever the header says. */
class ForceMcpClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set(AuthenticateAgentToken::HEADER_CLIENT, 'mcp');

        return $next($request);
    }
}
