<?php

namespace App\Services\NativeAgents\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;

class Remember extends WorkspaceTool
{
    public function name(): string
    {
        return 'remember';
    }

    public function label(): string
    {
        return 'Save a note to its private memory';
    }

    public function description(): string
    {
        return 'Save a long-term note to your own private memory (only you and the owner can read it). Use for durable facts, preferences and lessons, not chatter.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'note' => $schema->string()->description('The fact to remember.')->required(),
            'title' => $schema->string()->description('A short title.'),
        ];
    }

    protected function execute(array $args): string
    {
        $note = (string) ($args['note'] ?? '');
        $title = trim((string) ($args['title'] ?? '')) ?: Str::limit($note, 60);
        $item = $this->ctx->knowledge()->writeItem($this->ctx->agent->member, $this->ctx->memoryKb(), $title, $note, null, $this->ctx->run);

        return "Remembered (item {$item->id}).";
    }
}
