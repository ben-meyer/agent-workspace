<?php

namespace App\Services\NativeAgents;

use App\Models\McpServer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal MCP "streamable HTTP" client (JSON-RPC 2.0 over POST): initialize, tools/list, tools/call.
 * Handles both application/json and text/event-stream responses. Credentials come from the server's
 * encrypted column and go only into the HTTP auth header, never into a model's context.
 */
class McpClient
{
    public const PROTOCOL_VERSION = '2025-03-26';

    protected int $nextId = 1;

    protected ?string $sessionId = null;

    protected bool $initialized = false;

    public function __construct(protected McpServer $server, protected int $timeout = 30) {}

    /**
     * @return list<array{name: string, description: ?string, inputSchema: array}>
     */
    public function listTools(): array
    {
        $this->initialize();
        $tools = [];
        $cursor = null;
        $guard = 0;
        do {
            $result = $this->request('tools/list', $cursor ? ['cursor' => $cursor] : (object) []);
            foreach ($result['tools'] ?? [] as $tool) {
                if (! empty($tool['name'])) {
                    $tools[] = [
                        'name' => (string) $tool['name'],
                        'description' => isset($tool['description']) ? (string) $tool['description'] : null,
                        'inputSchema' => is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [],
                    ];
                }
            }
            $cursor = $result['nextCursor'] ?? null;
        } while ($cursor && ++$guard < 20);

        return $tools;
    }

    /**
     * @return array{text: string, is_error: bool}
     */
    public function callTool(string $name, array $arguments): array
    {
        $this->initialize();
        $result = $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $parts = [];
        foreach ($result['content'] ?? [] as $block) {
            $type = $block['type'] ?? 'text';
            $parts[] = $type === 'text' ? (string) ($block['text'] ?? '') : "[{$type} content omitted]";
        }
        if ($parts === [] && isset($result['structuredContent'])) {
            $parts[] = json_encode($result['structuredContent'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return ['text' => trim(implode("\n", $parts)), 'is_error' => (bool) ($result['isError'] ?? false)];
    }

    protected function initialize(): void
    {
        if ($this->initialized) {
            return;
        }
        $this->request('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'agent-workspace', 'version' => '1.0'],
        ]);
        $this->initialized = true;
        // Fire-and-forget notification; servers answer 202 (or ignore it).
        try {
            $this->http()->post($this->server->url, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        } catch (\Throwable) {
            // Not fatal.
        }
    }

    protected function request(string $method, array|object $params): array
    {
        $id = $this->nextId++;
        $response = $this->http()->post($this->server->url, [
            'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params,
        ]);
        if ($response->failed()) {
            throw new RuntimeException("MCP server answered HTTP {$response->status()} to {$method}.");
        }
        if ($sid = $response->header('Mcp-Session-Id')) {
            $this->sessionId = $sid;
        }
        $message = $this->decode($response, $id);
        if (isset($message['error'])) {
            throw new RuntimeException('MCP error: '.($message['error']['message'] ?? 'unknown error'));
        }

        return is_array($message['result'] ?? null) ? $message['result'] : [];
    }

    /** The JSON-RPC message answering $id, from a JSON body or an SSE stream. */
    protected function decode(Response $response, int $id): array
    {
        $body = (string) $response->body();
        if (str_contains(strtolower((string) $response->header('Content-Type')), 'text/event-stream')) {
            $found = null;
            foreach (preg_split('/\r?\n\r?\n/', $body) as $event) {
                $data = [];
                foreach (preg_split('/\r?\n/', $event) as $line) {
                    if (str_starts_with($line, 'data:')) {
                        $data[] = ltrim(substr($line, 5));
                    }
                }
                $json = json_decode(implode("\n", $data), true);
                if (is_array($json) && (($json['id'] ?? null) === $id) && (isset($json['result']) || isset($json['error']))) {
                    $found = $json;
                }
            }

            return $found ?? throw new RuntimeException('MCP server sent no response for the request.');
        }
        $json = json_decode($body, true);
        if (! is_array($json)) {
            throw new RuntimeException('MCP server sent an invalid response.');
        }
        // A batch reply: pick ours.
        if (array_is_list($json)) {
            foreach ($json as $item) {
                if (($item['id'] ?? null) === $id) {
                    return $item;
                }
            }
            throw new RuntimeException('MCP server sent no response for the request.');
        }

        return $json;
    }

    protected function http(): PendingRequest
    {
        $request = Http::timeout($this->timeout)->acceptJson()->asJson()
            ->withHeaders(['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => self::PROTOCOL_VERSION]);
        if ($this->sessionId) {
            $request = $request->withHeaders(['Mcp-Session-Id' => $this->sessionId]);
        }
        $secret = $this->server->credentials;
        if ($secret) {
            if ($this->server->auth_type === 'bearer') {
                $request = $request->withToken($secret);
            } elseif ($this->server->auth_type === 'header' && $this->server->auth_header) {
                $request = $request->withHeaders([$this->server->auth_header => $secret]);
            }
        }

        return $request;
    }
}
