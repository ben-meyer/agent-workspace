<?php

namespace App\Services\NativeAgents\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

class PostProgress extends WorkspaceTool
{
    public function name(): string
    {
        return 'post_progress';
    }

    public function label(): string
    {
        return 'Report progress';
    }

    public function description(): string
    {
        return 'Record a short progress note on your run (shown in the folded run trace). It does not post a chat message.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['message' => $schema->string()->description('One short sentence.')->required()];
    }

    protected function execute(array $args): string
    {
        $this->ctx->runs->step($this->ctx->run, 'progress', mb_substr((string) ($args['message'] ?? ''), 0, 240));

        return 'Progress recorded.';
    }

    public function handle(\Laravel\Ai\Tools\Request $request): \Stringable|string
    {
        // The step itself is the record; skip the generic "Used post_progress" duplicate.
        $args = $request->all();
        if (! $this->ctx->count($this->name())) {
            return 'The run was stopped (action limit reached); do not call more tools.';
        }

        return $this->execute($args);
    }
}
