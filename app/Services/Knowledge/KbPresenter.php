<?php

namespace App\Services\Knowledge;

use App\Models\KbItem;
use App\Models\KnowledgeBase;

/** JSON shapes shared by the KB pages. */
class KbPresenter
{
    public static function kb(KnowledgeBase $kb, ?string $access): array
    {
        $kb->loadMissing('memoryAgent.member');

        return [
            'id' => $kb->id,
            'slug' => $kb->slug,
            'name' => $kb->name,
            'description' => $kb->description,
            'instructions' => $kb->instructions,
            'allow_quoting' => (bool) $kb->allow_quoting,
            'is_memory' => $kb->isMemory(),
            'memory_agent' => $kb->memoryAgent?->member?->toCard(),
            'items_count' => $kb->items_count ?? $kb->items()->count(),
            'access' => $access,
            'updated_at' => $kb->updated_at?->toIso8601String(),
        ];
    }

    public static function item(KbItem $item, bool $withBody = false): array
    {
        $item->loadMissing('creator', 'updater');

        return [
            'id' => $item->id,
            'kb_id' => $item->knowledge_base_id,
            'kind' => $item->kind,
            'title' => $item->title,
            'size' => (int) $item->size,
            'mime' => $item->mime,
            'has_file' => (bool) $item->file_path,
            'index_status' => $item->index_status,
            'indexed_at' => $item->indexed_at?->toIso8601String(),
            'source_thread_id' => $item->source_thread_id,
            'created_by' => $item->creator?->toCard(),
            'updated_by' => ($item->updater ?? $item->creator)?->toCard(),
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
            'body' => $withBody ? (string) $item->body : null,
        ];
    }
}
