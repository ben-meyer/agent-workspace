<?php

namespace App\Jobs;

use App\Models\Run;
use App\Services\NativeAgents\NativeAgentRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a native agent with Laravel AI SDK on the queue, streaming into the thread over Reverb.
 */
class RunNativeAgent implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public int $runId) {}

    public function handle(NativeAgentRunner $runner): void
    {
        $run = Run::find($this->runId);
        if ($run && $run->isActive()) {
            $runner->run($run);
        }
    }
}
