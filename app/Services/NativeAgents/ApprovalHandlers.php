<?php

namespace App\Services\NativeAgents;

use App\Events\InboxUpdated;
use App\Jobs\ResumeNativeAgentRun;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\Message;
use App\Models\User;
use App\Services\Governance\Audit;
use App\Services\Messaging\MessagePoster;
use App\Services\Orchestration\WakeDispatcher;
use Throwable;

/** What happens when a human decides an approval this slice owns. */
class ApprovalHandlers
{
    /** A tool call decision resumes the paused run (the job waits until every call of the pause is decided). */
    public function toolCall(Approval $approval, string $decision, User $by): void
    {
        if ($approval->run_id) {
            ResumeNativeAgentRun::dispatch($approval->id);
        }
    }

    /** Approve = resume (the agent is re-woken in the thread with the person's note); deny = stop. */
    public function escalation(Approval $approval, string $decision, User $by): void
    {
        $run = $approval->run;
        if ($decision === 'deny') {
            Audit::record('escalation.stopped', ['actor' => $by, 'run' => $run, 'subject' => $approval]);

            return;
        }
        $agent = $approval->agent ?? $run?->agent;
        $thread = $approval->thread ?? $run?->thread;
        $channel = $approval->channel ?? $run?->channel;
        if (! $agent || ! $channel) {
            return;
        }
        $note = trim((string) ($approval->payload['note'] ?? ''));
        $body = "@{$agent->member->handle} Please carry on".($note !== '' ? ": {$note}" : '.');
        $poster = app(MessagePoster::class);
        try {
            $poster->post($by->ensureMember(), $channel, $thread, $body, ['on_behalf_of_user_id' => $by->id]);
            Audit::record('escalation.resumed', ['actor' => $by, 'run' => $run, 'subject' => $approval, 'inputs' => ['note' => $note]]);
        } catch (Throwable $e) {
            Audit::record('escalation.resume_failed', ['actor' => $by, 'run' => $run, 'subject' => $approval, 'outputs' => ['error' => $e->getMessage()]]);
        }
    }

    public function pausedThread(Approval $approval, string $decision, User $by): void
    {
        $thread = $approval->thread ?? ($approval->payload['thread_id'] ?? null ? \App\Models\Thread::find($approval->payload['thread_id']) : null);
        if (! $thread || $decision === 'deny' || $decision === 'cancel') {
            if ($thread) {
                Audit::record('thread.kept_paused', ['actor' => $by, 'subject' => $thread]);
            }

            return;
        }
        $thread->update(['paused_at' => null, 'paused_reason' => null, 'agent_turns_since_human' => 0]);
        Audit::record('thread.resumed', ['actor' => $by, 'subject' => $thread]);
        try {
            app(MessagePoster::class)->post($by->ensureMember(), $thread->channel, $thread, "Resumed by {$by->name}.",
                ['kind' => Message::KIND_SYSTEM, 'wake' => false, 'skip_hold' => true]);
        } catch (Throwable) {
            // The resume itself already happened.
        }
        // Pending mentions that were refused while paused are not replayed: a human re-mentions to continue.
        app(WakeDispatcher::class);
    }

    public function budgetRaise(Approval $approval, string $decision, User $by): void
    {
        if ($decision === 'deny' || $decision === 'cancel') {
            Audit::record('budget.raise_denied', ['actor' => $by, 'subject' => $approval]);

            return;
        }
        $agent = Agent::find($approval->payload['agent_id'] ?? $approval->agent_id);
        $limits = collect($approval->payload['limits'] ?? [])->only(BudgetRaiser::FIELDS)->map(fn ($v) => max(0, (int) $v))->all();
        if (! $agent || $limits === []) {
            return;
        }
        $before = collect($limits)->map(fn ($v, $k) => (int) $agent->{$k})->all();
        $agent->update($limits);
        // A fresh budget lifts the 80% warning flag so the next threshold warns again.
        $agent->currentUsage()->update(['warned_80' => false]);
        Audit::record('budget.raised', ['actor' => $by, 'subject' => $agent, 'inputs' => ['from' => $before], 'outputs' => ['to' => $limits]]);
    }
}
