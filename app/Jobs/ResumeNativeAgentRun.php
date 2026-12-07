<?php

namespace App\Jobs;

use App\Models\Approval;
use App\Models\Run;
use App\Services\NativeAgents\NativeAgentRunner;
use App\Services\Orchestration\RunManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Resumes a native run that stopped for tool approval, once every tool call of that pause has been decided.
 */
class ResumeNativeAgentRun implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public int $approvalId) {}

    public function handle(NativeAgentRunner $runner, RunManager $runs): void
    {
        $approval = Approval::find($this->approvalId);
        $pauseId = $approval?->payload['pause_id'] ?? null;
        if (! $approval || ! $approval->run_id || ! $pauseId) {
            return;
        }
        $siblings = Approval::where('run_id', $approval->run_id)->where('kind', Approval::TOOL_CALL)->get()
            ->filter(fn (Approval $a) => ($a->payload['pause_id'] ?? null) === $pauseId)->values();
        if ($siblings->contains(fn (Approval $a) => $a->isPending())) {
            return; // wait for the other calls of this pause
        }
        $state = $siblings->map(fn (Approval $a) => $a->payload['state'] ?? null)->filter()->first();
        if (! $state) {
            return;
        }
        // Claim the pause: only one worker resumes it.
        $claimed = Run::whereKey($approval->run_id)->where('status', Run::WAITING_APPROVAL)->update(['status' => Run::RUNNING]);
        if (! $claimed) {
            return;
        }
        $run = Run::find($approval->run_id);
        $runs->start($run);

        $decisions = [];
        foreach ($siblings as $a) {
            $decisions[$a->payload['tool_call_id']] = ['approved' => $a->status === Approval::APPROVED];
        }
        $runner->resume($run->refresh(), $state, $decisions);
    }
}
