<?php

namespace App\Services\NativeAgents;

use App\Models\Run;
use App\Services\Orchestration\RunManager;

/**
 * Placeholder: replaced by the native agents slice (Laravel AI SDK runner with tool policies).
 */
class NativeAgentRunner
{
    public function __construct(protected RunManager $runs) {}

    public function run(Run $run): void
    {
        $this->runs->finish($run, Run::FAILED, null, 'Native runner not implemented yet.');
    }
}
