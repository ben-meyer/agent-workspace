<?php

namespace App\Services\NativeAgents\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

class RequestKbAccess extends WorkspaceTool
{
    public function name(): string
    {
        return 'request_kb_access';
    }

    public function label(): string
    {
        return 'Request access to a knowledge base';
    }

    public function description(): string
    {
        return 'Ask the owner for read or write access to a KB you cannot use yet. You are not granted anything until a human approves.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kb' => $schema->string()->description('The KB (name, slug or id).')->required(),
            'access' => $schema->string()->enum(['read', 'write'])->required(),
            'reason' => $schema->string()->description('Why you need it.')->required(),
        ];
    }

    protected function execute(array $args): string
    {
        $kb = $this->ctx->resolveKb($args['kb'] ?? null);
        if (! $kb) {
            return 'No such knowledge base.';
        }
        $this->ctx->knowledge()->requestAccess($this->ctx->agent->member, $kb, (string) ($args['access'] ?? 'read'), (string) ($args['reason'] ?? ''), $this->ctx->run);

        return "Requested {$args['access']} access to {$kb->name}. A human has to approve it; carry on without it for now.";
    }
}
