<?php

namespace App\Jobs\Knowledge;

use App\Models\KbItem;
use App\Services\Knowledge\KbIndexer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Chunk, embed and index one KB item; re-run on every edit (old chunks are replaced). */
class IndexKbItem implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public KbItem $item) {}

    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(KbIndexer $indexer): void
    {
        $indexer->index($this->item);
    }

    public function failed(Throwable $e): void
    {
        KbItem::whereKey($this->item->id)->update(['index_status' => 'failed']);
    }
}
