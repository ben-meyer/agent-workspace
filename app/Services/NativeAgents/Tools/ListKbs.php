<?php

namespace App\Services\NativeAgents\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

class ListKbs extends WorkspaceTool
{
    public function name(): string
    {
        return 'list_kbs';
    }

    public function label(): string
    {
        return 'List knowledge bases';
    }

    public function description(): string
    {
        return 'List the knowledge bases (KBs) in the workspace and whether you can read or write each one.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function execute(array $args): string
    {
        $rows = $this->ctx->knowledge()->listFor($this->ctx->agent->member);
        if ($rows === []) {
            return 'No knowledge bases are visible to you.';
        }

        return collect($rows)->map(fn ($r) => "- [{$r['id']}] {$r['name']} (access: ".($r['access'] ?? 'none').", {$r['items']} items)".($r['description'] ? ": {$r['description']}" : ''))->implode("\n");
    }
}
