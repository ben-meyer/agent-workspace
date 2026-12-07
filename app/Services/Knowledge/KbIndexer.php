<?php

namespace App\Services\Knowledge;

use App\Models\KbItem;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Chunk, embed and write kb_chunks for an item (replacing any old chunks).
 * The embedding column is an untyped pgvector `vector`, written with raw SQL.
 */
class KbIndexer
{
    public function __construct(protected Chunker $chunker, protected Embedder $embedder) {}

    public function index(KbItem $item): KbItem
    {
        $item = $item->fresh() ?? $item;
        $item->forceFill(['index_status' => 'indexing'])->saveQuietly();

        try {
            $body = trim((string) $item->body);
            if ($item->kind === 'file' && $body === '') {
                // Stored, but nothing we can read: not searchable.
                $this->deleteChunks($item);
                $item->forceFill(['index_status' => 'not_searchable', 'indexed_at' => null])->saveQuietly();

                return $item;
            }

            $text = trim($item->title."\n\n".$body);
            $chunks = $this->chunker->chunk($text);
            $vectors = $chunks === [] ? [] : $this->embedder->embed($chunks);

            DB::transaction(function () use ($item, $chunks, $vectors) {
                $this->deleteChunks($item);
                $now = now();
                $pgsql = DB::getDriverName() === 'pgsql';
                foreach ($chunks as $i => $content) {
                    $literal = Embedder::literal($vectors[$i]);
                    if ($pgsql) {
                        DB::insert(
                            'INSERT INTO kb_chunks (kb_item_id, knowledge_base_id, position, content, embedding, created_at, updated_at) VALUES (?, ?, ?, ?, ?::vector, ?, ?)',
                            [$item->id, $item->knowledge_base_id, $i, $content, $literal, $now, $now],
                        );
                    } else {
                        DB::table('kb_chunks')->insert([
                            'kb_item_id' => $item->id, 'knowledge_base_id' => $item->knowledge_base_id, 'position' => $i,
                            'content' => $content, 'embedding' => json_encode($vectors[$i]), 'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                }
            });

            $item->forceFill(['index_status' => 'indexed', 'indexed_at' => now()])->saveQuietly();
        } catch (Throwable $e) {
            $item->forceFill(['index_status' => 'failed'])->saveQuietly();
            throw $e;
        }

        return $item;
    }

    public function deleteChunks(KbItem $item): void
    {
        DB::table('kb_chunks')->where('kb_item_id', $item->id)->delete();
    }
}
