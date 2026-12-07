<?php

namespace App\Services\AgentApi;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A JSON error of the agent API: {"error": "<code>", "message": "..."} plus optional extra keys.
 * Shared by the HTTP controllers and the MCP tools.
 */
class AgentApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  merged into the JSON body
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public function toArray(): array
    {
        return ['error' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra;
    }

    public function render(): JsonResponse
    {
        return response()->json($this->toArray(), $this->status, $this->headers);
    }

    public function report(): bool
    {
        return false;
    }
}
