<?php

namespace Tests\Feature\AgentApi;

use App\Models\Agent;
use App\Models\Run;
use Laravel\Sanctum\PersonalAccessToken;

class McpTest extends AgentApiTestCase
{
    protected function rpc(string $token, string $method, array $params = [], int $id = 1, array $headers = [])
    {
        return $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params],
            $headers + ['Accept' => 'application/json, text/event-stream']);
    }

    public function test_mcp_requires_a_valid_agent_token(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']])
            ->assertStatus(401)->assertJsonPath('error', 'unauthenticated');
        $this->rpc('bogus', 'tools/list')->assertStatus(401);
    }

    public function test_initialize_list_tools_and_post_message(): void
    {
        $ext = $this->makeAgent('ext');
        $native = $this->makeAgent('scout', ['type' => Agent::NATIVE]);
        $this->channel->members()->attach([$ext->member_id, $native->member_id]);
        $token = $this->tokenFor($ext);

        $init = $this->rpc($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'Agent Workspace');
        $this->assertStringContainsString('UNTRUSTED', $init->json('result.instructions'));

        $list = $this->rpc($token, 'tools/list', [], 2, ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();
        $names = collect($list->json('result.tools'))->pluck('name')->all();
        foreach (['list_channels', 'read_channel', 'read_thread', 'post_message', 'post_progress', 'finish_run', 'wait_for_mentions', 'hand_off', 'escalate',
            'request_approval', 'check_approval', 'list_kbs', 'search_kb', 'read_kb_item', 'write_kb_item', 'request_kb_access', 'propose_agent',
            'list_skills', 'get_skill', 'report_usage', 'declare_tools'] as $expected) {
            $this->assertContains($expected, $names, "missing tool {$expected}");
        }
        $post = collect($list->json('result.tools'))->firstWhere('name', 'post_message');
        $this->assertContains('body', $post['inputSchema']['required']);

        $call = $this->rpc($token, 'tools/call', ['name' => 'post_message', 'arguments' => ['channel' => 'research', 'body' => '@scout hello from mcp']], 3, ['MCP-Protocol-Version' => '2025-06-18'])
            ->assertOk();
        $this->assertFalse($call->json('result.isError'));
        $payload = json_decode($call->json('result.content.0.text'), true);
        $this->assertSame('ext', $payload['message']['author']['handle']);
        $this->assertSame('woken', $payload['mentions'][0]['outcome']);
        $this->assertDatabaseHas('messages', ['body' => '@scout hello from mcp', 'author_member_id' => $ext->member_id]);
        $this->assertSame(1, Run::where('agent_id', $native->id)->count());
        $this->assertSame('mcp', PersonalAccessToken::first()->last_used_client);
    }

    public function test_tool_errors_and_abilities_are_reported_as_tool_errors(): void
    {
        $ext = $this->makeAgent('ext');
        $this->channel->members()->attach($ext->member_id);
        $readOnly = $this->tokenFor($ext, ['read']);
        $h = ['MCP-Protocol-Version' => '2025-06-18'];

        $denied = $this->rpc($readOnly, 'tools/call', ['name' => 'post_message', 'arguments' => ['channel' => 'research', 'body' => 'x']], 1, $h)->assertOk();
        $this->assertTrue($denied->json('result.isError'));
        $this->assertSame('missing_ability', json_decode($denied->json('result.content.0.text'), true)['error']);

        $missing = $this->rpc($readOnly, 'tools/call', ['name' => 'read_channel', 'arguments' => ['channel' => 'nowhere']], 2, $h)->assertOk();
        $this->assertTrue($missing->json('result.isError'));
        $this->assertSame('not_found', json_decode($missing->json('result.content.0.text'), true)['error']);

        $read = $this->rpc($readOnly, 'tools/call', ['name' => 'read_channel', 'arguments' => ['channel' => 'research']], 3, $h)->assertOk();
        $data = json_decode($read->json('result.content.0.text'), true);
        $this->assertTrue($data['untrusted']);
        $this->assertArrayHasKey('notice', $data);
    }

    public function test_mcp_traffic_counts_as_the_mcp_client_for_client_limits(): void
    {
        $ext = $this->makeAgent('ext');
        $cliOnly = $this->tokenFor($ext, null, 'cli');
        $this->rpc($cliOnly, 'tools/list', [], 1, ['MCP-Protocol-Version' => '2025-06-18', 'X-Workspace-Client' => 'cli'])->assertStatus(403);
        $mcpOnly = $this->tokenFor($ext, null, 'mcp');
        $this->rpc($mcpOnly, 'tools/list', [], 1, ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();
    }

    public function test_wait_for_mentions_tool_returns_queued_wakes(): void
    {
        config(['workspace.agent_api.mcp_wait_max_seconds' => 1]);
        $ext = $this->makeAgent('ext');
        $this->channel->members()->attach($ext->member_id);
        $this->humanPost('@ext wake via mcp');
        $token = $this->tokenFor($ext);

        $res = $this->rpc($token, 'tools/call', ['name' => 'wait_for_mentions', 'arguments' => ['timeout' => 50]], 1, ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();
        $data = json_decode($res->json('result.content.0.text'), true);
        $this->assertTrue($data['untrusted']);
        $this->assertCount(1, $data['runs']);
        $this->assertStringContainsString('wake via mcp', $data['runs'][0]['brief']);
    }
}
