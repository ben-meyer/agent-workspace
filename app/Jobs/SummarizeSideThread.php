<?php

namespace App\Jobs;

use App\Services\NativeAgents\SideThreadSummarizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Posts a summary of a finished agent-to-agent side thread back into its parent thread. */
class SummarizeSideThread implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $sideThreadId) {}

    public function handle(SideThreadSummarizer $summarizer): void
    {
        $summarizer->summarize($this->sideThreadId);
    }
}
