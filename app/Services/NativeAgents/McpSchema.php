<?php

namespace App\Services\NativeAgents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** Converts a remote tool's JSON Schema "inputSchema" into AI SDK schema types. */
class McpSchema
{
    /**
     * @return array{0: array<string, Type>, 1: list<string>}  [properties, keys sent as JSON strings that must be decoded]
     */
    public static function properties(JsonSchema $schema, array $inputSchema): array
    {
        $required = (array) ($inputSchema['required'] ?? []);
        $out = [];
        $encoded = [];
        foreach ((array) ($inputSchema['properties'] ?? []) as $key => $def) {
            if (! is_array($def)) {
                $def = [];
            }
            [$type, $isJson] = self::type($schema, $def);
            if ($isJson) {
                $encoded[] = (string) $key;
            }
            $out[(string) $key] = in_array($key, $required, true) ? $type->required() : $type;
        }

        return [$out, $encoded];
    }

    /** @return array{0: Type, 1: bool} */
    protected static function type(JsonSchema $schema, array $def, int $depth = 0): array
    {
        $kind = $def['type'] ?? 'string';
        if (is_array($kind)) {
            $kind = collect($kind)->first(fn ($t) => $t !== 'null') ?? 'string';
        }
        $isJson = false;
        $type = match ($kind) {
            'integer' => $schema->integer(),
            'number' => $schema->number(),
            'boolean' => $schema->boolean(),
            'array' => (function () use ($schema, $def, $depth) {
                $arr = $schema->array();
                if (is_array($def['items'] ?? null) && $depth < 3) {
                    $arr = $arr->items(self::type($schema, $def['items'], $depth + 1)[0]);
                } else {
                    $arr = $arr->items($schema->string());
                }

                return $arr;
            })(),
            'object' => (function () use ($schema, $def, $depth, &$isJson) {
                if (! empty($def['properties']) && $depth < 3) {
                    $props = [];
                    foreach ($def['properties'] as $k => $d) {
                        $props[$k] = self::type($schema, is_array($d) ? $d : [], $depth + 1)[0];
                    }

                    return $schema->object($props);
                }
                $isJson = true;

                return $schema->string();
            })(),
            default => $schema->string(),
        };
        $description = (string) ($def['description'] ?? '');
        if ($isJson) {
            $description = trim($description.' (Send as a JSON-encoded object.)');
        }
        if ($description !== '') {
            $type = $type->description($description);
        }
        if (! empty($def['enum']) && is_array($def['enum']) && in_array($kind, ['string', 'integer', 'number'], true)) {
            $type = $type->enum($def['enum']);
        }

        return [$type, $isJson];
    }
}
