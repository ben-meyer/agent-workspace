<?php

namespace App\Providers;

use App\Events\RunUpdated;
use App\Jobs\SummarizeSideThread;
use App\Models\Approval;
use App\Services\Governance\ApprovalService;
use App\Services\NativeAgents\ApprovalHandlers;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings, approval handlers and hooks owned by the NativeAgents slice.
 */
class NativeAgentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ApprovalHandlers::class);
    }

    public function boot(): void
    {
        $approvals = $this->app->make(ApprovalService::class);
        $handlers = $this->app->make(ApprovalHandlers::class);
        $approvals->handle(Approval::TOOL_CALL, $handlers->toolCall(...));
        $approvals->handle(Approval::ESCALATION, $handlers->escalation(...));
        $approvals->handle(Approval::PAUSED_THREAD, $handlers->pausedThread(...));
        $approvals->handle(Approval::BUDGET_RAISE, $handlers->budgetRaise(...));

        // When the last run of a side thread finishes, summarise the exchange back into the parent thread.
        Event::listen(RunUpdated::class, function (RunUpdated $event) {
            $run = $event->run;
            if ($run->thread_id && ! $run->isActive() && $run->thread?->is_side_thread) {
                SummarizeSideThread::dispatch($run->thread_id);
            }
        });
    }
}
