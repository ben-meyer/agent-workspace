<?php

namespace App\Services\NativeAgents\Tools;

use App\Services\NativeAgents\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class Recall extends WorkspaceTool
{
    public function name(): string
    {
        return 'recall';
    }

    public function label(): string
    {
        return 'Search its private memory';
    }

    public function description(): string
    {
        return 'Search your own private memory for notes you saved earlier.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['query' => $schema->string()->description('What to recall.')->required()];
    }

    protected function execute(array $args): string
    {
        $hits = $this->ctx->knowledge()->search($this->ctx->agent->member, $this->ctx->memoryKb(), (string) ($args['query'] ?? ''), 5, $this->ctx->run);
        if ($hits === []) {
            return 'Nothing in memory matches.';
        }

        return ToolContext::untrusted('agent-memory', collect($hits)->map(fn ($h) => "{$h['title']}\n{$h['excerpt']}")->implode("\n---\n"));
    }
}
