<?php

namespace App\Services\NativeAgents;

use App\Models\Agent;
use App\Models\AgentToolPolicy;
use App\Models\McpServerTool;

class ToolPolicies
{
    /** Built-in workspace tools: reads and memory are allowed; writing to a KB asks. */
    public const WORKSPACE = [
        'list_kbs' => AgentToolPolicy::ALLOW,
        'search_kb' => AgentToolPolicy::ALLOW,
        'read_kb_item' => AgentToolPolicy::ALLOW,
        'write_kb_item' => AgentToolPolicy::ASK,
        'request_kb_access' => AgentToolPolicy::ALLOW,
        'remember' => AgentToolPolicy::ALLOW,
        'recall' => AgentToolPolicy::ALLOW,
        'post_progress' => AgentToolPolicy::ALLOW,
        'escalate' => AgentToolPolicy::ALLOW,
    ];

    /**
     * The policy that is actually enforced for a remote tool: a tool nobody has reviewed
     * (new, changed or removed) is denied whatever the stored policy says.
     */
    public static function effective(Agent $agent, McpServerTool $tool): string
    {
        if ($tool->review_status !== 'reviewed') {
            return AgentToolPolicy::DENY;
        }
        $policy = AgentToolPolicy::where('agent_id', $agent->id)->where('mcp_server_tool_id', $tool->id)->value('policy');

        return in_array($policy, [AgentToolPolicy::ALLOW, AgentToolPolicy::ASK], true) ? $policy : AgentToolPolicy::DENY;
    }
}
