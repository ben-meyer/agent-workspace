<?php

namespace App\Services\NativeAgents;

use App\Models\AgentToolPolicy;
use App\Models\McpServer;
use App\Models\McpServerTool;
use App\Services\Governance\Audit;
use Throwable;

/**
 * Keeps mcp_server_tools in step with what a remote server lists.
 *  - new tool: review_status "new"; every attached agent's policy for it is deny
 *  - changed description (sha256 differs): "changed", previous description kept, policies forced back to deny
 *  - tool the server no longer lists: "removed"
 * Tools are only usable by an agent once reviewed (see ToolPolicies), so flagged tools stay off until a human reviews them.
 */
class McpToolSync
{
    /** @return array{new: int, changed: int, removed: int, total: int} */
    public function sync(McpServer $server, ?McpClient $client = null): array
    {
        $client ??= new McpClient($server);
        try {
            $listed = $client->listTools();
        } catch (Throwable $e) {
            $server->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);
            Audit::record('mcp_server.sync_failed', ['subject' => $server, 'outputs' => ['error' => $e->getMessage()]]);
            throw $e;
        }

        $counts = ['new' => 0, 'changed' => 0, 'removed' => 0, 'total' => count($listed)];
        $seen = [];
        foreach ($listed as $item) {
            $seen[] = $item['name'];
            $hash = hash('sha256', (string) $item['description']);
            $tool = $server->tools()->where('name', $item['name'])->first();

            if (! $tool) {
                $tool = $server->tools()->create([
                    'name' => $item['name'], 'description' => $item['description'], 'description_hash' => $hash,
                    'input_schema' => $item['inputSchema'], 'review_status' => 'new',
                ]);
                $this->denyEverywhere($server, $tool);
                $counts['new']++;

                continue;
            }
            if ($tool->review_status === 'removed') {
                $tool->update(['review_status' => 'new', 'description' => $item['description'], 'description_hash' => $hash, 'input_schema' => $item['inputSchema']]);
                $this->denyEverywhere($server, $tool);
                $counts['new']++;

                continue;
            }
            if ($tool->description_hash !== $hash) {
                $tool->update([
                    'previous_description' => $tool->description,
                    'description' => $item['description'],
                    'description_hash' => $hash,
                    'input_schema' => $item['inputSchema'],
                    'review_status' => 'changed',
                ]);
                $this->denyEverywhere($server, $tool);
                $counts['changed']++;

                continue;
            }
            $tool->update(['input_schema' => $item['inputSchema']]);
        }
        foreach ($server->tools()->whereNotIn('name', $seen)->where('review_status', '!=', 'removed')->get() as $gone) {
            $gone->update(['review_status' => 'removed']);
            $counts['removed']++;
        }

        $server->update(['last_synced_at' => now(), 'last_error' => null]);
        Audit::record('mcp_server.synced', ['subject' => $server, 'outputs' => $counts]);

        return $counts;
    }

    protected function denyEverywhere(McpServer $server, McpServerTool $tool): void
    {
        foreach ($server->agents()->pluck('agents.id') as $agentId) {
            AgentToolPolicy::updateOrCreate(
                ['agent_id' => $agentId, 'mcp_server_tool_id' => $tool->id],
                ['policy' => AgentToolPolicy::DENY],
            );
        }
    }

    /** A human reviewed the tool: it can now be given a policy. */
    public function markReviewed(McpServerTool $tool): void
    {
        $tool->update(['review_status' => 'reviewed']);
        Audit::record('mcp_tool.reviewed', ['subject' => $tool, 'outputs' => ['server' => $tool->mcp_server_id, 'tool' => $tool->name]]);
    }
}
