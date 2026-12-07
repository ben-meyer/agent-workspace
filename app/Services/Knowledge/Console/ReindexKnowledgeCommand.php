<?php

namespace App\Services\Knowledge\Console;

use App\Jobs\Knowledge\IndexKbItem;
use App\Models\Agent;
use App\Models\KbItem;
use App\Services\Knowledge\MemoryKb;
use Illuminate\Console\Command;

class ReindexKnowledgeCommand extends Command
{
    protected $signature = 'knowledge:reindex {--all : Re-embed every item, not just pending/failed ones} {--sync : Index in this process instead of the queue}';

    protected $description = 'Index pending KB items and make sure every agent has a memory KB';

    public function handle(): int
    {
        Agent::query()->each(fn (Agent $a) => MemoryKb::ensureFor($a));

        $query = KbItem::query()->when(! $this->option('all'), fn ($q) => $q->whereIn('index_status', ['pending', 'failed']));
        $count = 0;
        $query->each(function (KbItem $item) use (&$count) {
            $this->option('sync') ? IndexKbItem::dispatchSync($item) : IndexKbItem::dispatch($item);
            $count++;
        });
        $this->info("Queued {$count} item(s) for indexing.");

        return self::SUCCESS;
    }
}
