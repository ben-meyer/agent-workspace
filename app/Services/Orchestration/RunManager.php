<?php

namespace App\Services\Orchestration;

use App\Events\AgentStatusChanged;
use App\Events\RunUpdated;
use App\Models\Approval;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\Setting;
use App\Models\User;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use App\Services\Governance\BudgetGuard;
use App\Services\Messaging\MessagePoster;

/**
 * Run lifecycle: start, steps, workspace actions, finish, stop, escalation and the circuit breaker.
 */
class RunManager
{
    public function start(Run $run): Run
    {
        $run->update(['status' => Run::RUNNING, 'started_at' => $run->started_at ?? now(), 'delivered_at' => $run->delivered_at ?? now()]);
        $this->setAgentStatus($run, 'working');
        RunUpdated::dispatch($run);

        return $run;
    }

    public function step(Run $run, string $kind, string $label, array $detail = [], string $status = 'done'): RunStep
    {
        $step = $run->steps()->create(compact('kind', 'label', 'detail', 'status'));
        $run->increment('steps_count');
        RunUpdated::dispatch($run->refresh(), $step);

        return $step;
    }

    /**
     * Count a workspace action (post or workspace tool call). Returns false and stops the run on breach.
     */
    public function action(Run $run, string $label): bool
    {
        if (LoopGuard::actionsExceeded($run)) {
            $this->breach($run, 'Run reached its workspace action limit ('.LoopGuard::limit('actions_per_run').').');

            return false;
        }
        $run->increment('actions_count');

        return true;
    }

    public function addCost(Run $run, int $tokensIn, int $tokensOut, int $costMicros, bool $reported = false): void
    {
        $run->increment('tokens_in', $tokensIn);
        $run->increment('tokens_out', $tokensOut);
        $run->increment('cost_micros', $costMicros);
        if ($reported) {
            $run->update(['cost_reported' => true]);
        }
        BudgetGuard::recordCost($run->agent, $tokensIn + $tokensOut, $costMicros);
        if (BudgetGuard::runDenial($run->agent) && $run->agent->monthly_cost_limit_micros > 0
            && $run->agent->currentUsage()->cost_micros >= $run->agent->monthly_cost_limit_micros) {
            $this->breach($run, 'Monthly cost budget reached.');
        }
    }

    public function finish(Run $run, string $status = Run::COMPLETED, ?string $summary = null, ?string $error = null): Run
    {
        if (! $run->isActive()) {
            return $run;
        }
        $run->update([
            'status' => $status,
            'summary' => $summary ?? $run->summary,
            'error' => $error,
            'finished_at' => now(),
        ]);
        $agent = $run->agent;
        if (in_array($status, [Run::FAILED, Run::BREACHED], true)) {
            $agent->increment('consecutive_failures');
            if ($agent->consecutive_failures >= (int) Setting::get('limits.circuit_breaker_failures')) {
                $agent->update(['status' => 'paused', 'paused_reason' => 'Circuit breaker: '.$agent->consecutive_failures.' failed or breached runs in a row.']);
                Audit::record('agent.circuit_breaker', ['actor' => $agent, 'run' => $run]);
                AgentStatusChanged::dispatch($agent);
            }
        } elseif ($status === Run::COMPLETED) {
            $agent->update(['consecutive_failures' => 0]);
        }
        if ($agent->status !== 'paused') {
            $this->setAgentStatus($run, $agent->runs()->whereIn('status', Run::ACTIVE)->exists() ? 'working' : 'idle');
        }
        Audit::record('run.finished', [
            'actor' => $agent, 'run' => $run, 'subject' => $run,
            'outputs' => ['status' => $status, 'summary' => $summary, 'error' => $error],
            'cost_micros' => (int) $run->cost_micros,
        ]);
        RunUpdated::dispatch($run->refresh());
        app(WakeDispatcher::class)->drainQueue($agent);

        return $run;
    }

    public function stop(Run $run, Member $by): Run
    {
        $run->update(['stopped_by_member_id' => $by->id]);
        Audit::record('run.stopped', ['actor' => $by, 'run' => $run, 'subject' => $run]);

        return $this->finish($run, Run::STOPPED, 'Stopped by '.$by->name);
    }

    public function breach(Run $run, string $reason): void
    {
        $this->step($run, 'progress', $reason, [], 'failed');
        $this->finish($run, Run::BREACHED, null, $reason);
        $this->escalate($run, $reason);
    }

    /**
     * Escalate to the agent's manager (wakes it if it is an agent) or, at the top, to the invoker's inbox.
     */
    public function escalate(Run $run, string $reason): void
    {
        $agent = $run->agent;
        $manager = $agent->manager;
        Audit::record('run.escalated', ['actor' => $agent, 'run' => $run, 'inputs' => ['reason' => $reason]]);
        if ($manager && $manager->isAgent() && $manager->agent && $run->thread) {
            // Escalation flows up: post the note without triggering mention wakes, then wake the
            // manager directly (no wake-permission or depth check — reports may always escalate).
            $message = app(MessagePoster::class)->post($agent->member, $run->channel, $run->thread,
                "@{$manager->handle} Escalating: {$reason}",
                ['kind' => Message::KIND_SYSTEM, 'run' => $run, 'meta' => ['escalation' => true], 'count_action' => false, 'wake' => false, 'skip_hold' => true]);
            if (app(WakeDispatcher::class)->escalateTo($manager->agent, $message, $run)) {
                return;
            }
        }
        app(ApprovalService::class)->request([
            'kind' => Approval::ESCALATION,
            'run' => $run,
            'title' => "{$agent->member->name} escalated",
            'action_summary' => 'Review the thread and decide whether the agent should continue.',
            'reason' => $reason,
            'approver' => ApprovalService::approverFor($run),
        ]);
    }

    protected function setAgentStatus(Run $run, string $status): void
    {
        $agent = $run->agent;
        if ($agent->status !== 'paused' && $agent->status !== $status) {
            $agent->update(['status' => $status]);
            AgentStatusChanged::dispatch($agent);
        }
    }

    public static function ownerUser(): ?User
    {
        return User::owner();
    }
}
