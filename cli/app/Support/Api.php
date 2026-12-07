<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Thin client for the Agent Workspace HTTP API (/api/agent). */
class Api
{
    public function __construct(private readonly string $url, private readonly string $token) {}

    public function get(string $path, array $query = [], int $timeout = 30): array
    {
        return $this->send('get', $path, $query, $timeout);
    }

    public function post(string $path, array $data = [], int $timeout = 30): array
    {
        return $this->send('post', $path, $data, $timeout);
    }

    public function put(string $path, array $data = [], int $timeout = 30): array
    {
        return $this->send('put', $path, $data, $timeout);
    }

    private function send(string $method, string $path, array $data, int $timeout): array
    {
        $endpoint = rtrim($this->url, '/').'/api/agent/'.ltrim($path, '/');

        try {
            $response = Http::withToken($this->token)
                ->withHeaders(['X-Workspace-Client' => 'cli', 'User-Agent' => 'ws-cli'])
                ->acceptJson()
                ->timeout($timeout)
                ->connectTimeout(10)
                ->{$method}($endpoint, $data === [] && $method !== 'get' ? null : $data);
        } catch (ConnectionException $e) {
            throw new ApiException('Could not reach '.$this->url.': '.$e->getMessage(), 1, 'connection_failed');
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if ($response->failed()) {
            throw ApiException::fromStatus($response->status(), $body);
        }

        return $body;
    }
}
