<?php

namespace App\Services\NativeAgents;

use App\Models\AgentToolPolicy;
use App\Services\NativeAgents\Tools\Escalate;
use App\Services\NativeAgents\Tools\GovernedTool;
use App\Services\NativeAgents\Tools\ListKbs;
use App\Services\NativeAgents\Tools\McpRemoteTool;
use App\Services\NativeAgents\Tools\PostProgress;
use App\Services\NativeAgents\Tools\ReadKbItem;
use App\Services\NativeAgents\Tools\Recall;
use App\Services\NativeAgents\Tools\Remember;
use App\Services\NativeAgents\Tools\RequestKbAccess;
use App\Services\NativeAgents\Tools\SearchKb;
use App\Services\NativeAgents\Tools\WriteKbItem;

/** Builds the tool list for a run: workspace tools plus the allow/ask tools of attached MCP servers. */
class ToolCatalog
{
    /** @return list<GovernedTool> */
    public function forRun(ToolContext $ctx): array
    {
        $tools = [];
        foreach ([ListKbs::class, SearchKb::class, ReadKbItem::class, WriteKbItem::class, RequestKbAccess::class, Remember::class, Recall::class, PostProgress::class, Escalate::class] as $class) {
            $tool = new $class($ctx);
            $policy = ToolPolicies::WORKSPACE[$tool->name()] ?? AgentToolPolicy::DENY;
            if ($policy !== AgentToolPolicy::DENY) {
                $tools[] = new $class($ctx, $policy);
            }
        }
        foreach ($ctx->agent->mcpServers()->with('tools')->get() as $server) {
            foreach ($server->tools as $tool) {
                $policy = ToolPolicies::effective($ctx->agent, $tool);
                if ($policy !== AgentToolPolicy::DENY) {
                    $tools[] = new McpRemoteTool($ctx, $server, $tool, $policy);
                }
            }
        }

        return $tools;
    }
}
