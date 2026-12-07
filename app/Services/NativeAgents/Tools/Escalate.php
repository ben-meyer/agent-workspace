<?php

namespace App\Services\NativeAgents\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

class Escalate extends WorkspaceTool
{
    public function name(): string
    {
        return 'escalate';
    }

    public function label(): string
    {
        return 'Escalate';
    }

    public function description(): string
    {
        return 'Hand the problem to your manager (or the human who invoked you) when you are blocked, over budget or unsure. Then stop working on it.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['reason' => $schema->string()->description('What is blocking you and what you need.')->required()];
    }

    protected function execute(array $args): string
    {
        $this->ctx->runs->escalate($this->ctx->run, (string) ($args['reason'] ?? 'Escalated by the agent.'));

        return 'Escalated. Stop working on this now and finish with a one-line note.';
    }
}
