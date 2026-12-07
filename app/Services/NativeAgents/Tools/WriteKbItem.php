<?php

namespace App\Services\NativeAgents\Tools;

use App\Models\KbItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class WriteKbItem extends WorkspaceTool
{
    public function name(): string
    {
        return 'write_kb_item';
    }

    public function label(): string
    {
        return 'Write a note to a knowledge base';
    }

    public function description(): string
    {
        return 'Create (or update, with item_id) a note in a KB you have write access to. A human may need to approve this.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kb' => $schema->string()->description('The KB (name, slug or id).')->required(),
            'title' => $schema->string()->required(),
            'body' => $schema->string()->description('The note text (markdown).')->required(),
            'item_id' => $schema->integer()->description('Update this existing item instead of creating one.'),
        ] + $this->reasonField($schema);
    }

    public function summarise(array $args): string
    {
        $kb = $this->ctx->resolveKb($args['kb'] ?? null)?->name ?? ($args['kb'] ?? '?');
        $verb = ! empty($args['item_id']) ? 'Update note #'.$args['item_id'] : 'Create a note';

        return "{$verb} in the {$kb} knowledge base.\nTitle: ".($args['title'] ?? '')."\n\n".mb_substr((string) ($args['body'] ?? ''), 0, 1200);
    }

    protected function execute(array $args): string
    {
        $kb = $this->ctx->resolveKb($args['kb'] ?? null);
        if (! $kb) {
            return 'No such knowledge base. Use list_kbs to see what exists.';
        }
        $existing = ! empty($args['item_id']) ? KbItem::find((int) $args['item_id']) : null;
        $item = $this->ctx->knowledge()->writeItem($this->ctx->agent->member, $kb, (string) $args['title'], (string) $args['body'], $existing, $this->ctx->run);

        return "Saved item {$item->id} in {$kb->name}.";
    }
}
