<?php

namespace App\Services\Orchestration;

use App\Events\AgentWoken;
use App\Jobs\RunNativeAgent;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\Message;
use App\Models\MessageMention;
use App\Models\Run;
use App\Models\Thread;
use App\Services\Governance\Access;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use App\Services\Governance\BudgetGuard;
use App\Services\Messaging\MessagePoster;

/**
 * An @mention is the trigger that wakes an agent. This decides whether it does, creates the Run,
 * and delivers it: native agents run on a queue; external agents get the wake now if reachable,
 * otherwise it queues until they next connect.
 */
class WakeDispatcher
{
    public function __construct(protected RunManager $runs) {}

    /**
     * @param  array{run?: Run|null}  $context  the run that posted the message, if an agent posted it
     */
    public function handle(Message $message, array $context = []): void
    {
        $parentRun = $context['run'] ?? null;
        $author = $message->author;
        foreach ($message->mentions()->with('member.agent')->get() as $mention) {
            $member = $mention->member;
            if (! $member->isAgent() || ! $member->agent) {
                $mention->update(['outcome' => MessageMention::HUMAN]);

                continue;
            }
            if ($member->id === $author->id) {
                continue;
            }
            [$outcome, $run, $note] = $this->wake($member->agent, $message, $parentRun);
            $mention->update(['outcome' => $outcome, 'run_id' => $run?->id]);
            if ($note) {
                $meta = $message->meta ?? [];
                $meta['wake_notes'][] = ['member_id' => $member->id, 'outcome' => $outcome, 'note' => $note];
                $message->update(['meta' => $meta]);
            }
        }
    }

    /**
     * @return array{0: string, 1: Run|null, 2: string|null}
     */
    public function wake(Agent $agent, Message $message, ?Run $parentRun = null): array
    {
        $author = $message->author;
        $channel = $message->channel;
        $thread = $message->thread ?? $this->threadFor($message);

        if (! $channel->hasMember($agent->member)) {
            return [MessageMention::NO_PERMISSION, null, "{$agent->member->name} isn't in this channel."];
        }
        // Human or agent waker: permission check. A manager agent may always wake its reports; peers may
        // mention each other in threads they both belong to.
        $wakerIsPeerAgent = $author->isAgent() && $parentRun !== null;
        if (! $wakerIsPeerAgent && ($denial = Access::wakeDenial($author, $agent, $channel))) {
            return [MessageMention::NO_PERMISSION, null, $denial];
        }
        if ($agent->status === 'paused') {
            return [MessageMention::LIMIT, null, "{$agent->member->name} is paused: {$agent->paused_reason}"];
        }
        if ($denial = BudgetGuard::runDenial($agent)) {
            return [MessageMention::LIMIT, null, $denial];
        }

        $depth = $parentRun ? $parentRun->depth + 1 : 0;
        if ($parentRun && LoopGuard::depthExceeded($depth)) {
            $this->runs->escalate($parentRun, 'Hand-off refused: delegation depth limit ('.LoopGuard::limit('delegation_depth').') reached.');

            return [MessageMention::LIMIT, null, 'Delegation depth limit reached.'];
        }
        if ($author->isAgent()) {
            if (LoopGuard::threadTurnsExceeded($thread)) {
                $this->pauseThread($thread, $parentRun, 'Agents took '.LoopGuard::limit('agent_turns_without_human').' turns without a human message.');

                return [MessageMention::LIMIT, null, 'Thread paused: too many agent turns without a human.'];
            }
            if (LoopGuard::pairExceeded($thread)) {
                $this->pauseThread($thread, $parentRun, 'Two agents went back and forth '.LoopGuard::limit('pair_exchanges').' times.');

                return [MessageMention::LIMIT, null, 'Paused: too many exchanges between the same two agents.'];
            }
        }

        $run = Run::create([
            'agent_id' => $agent->id,
            'channel_id' => $channel->id,
            'thread_id' => $thread->id,
            'trigger_message_id' => $message->id,
            'invoker_user_id' => $author->isHuman() ? $author->user?->id : $parentRun?->invoker_user_id,
            'delegated_by_agent_id' => $author->isAgent() ? $author->agent?->id : null,
            'parent_run_id' => $parentRun?->id,
            'depth' => $depth,
            'status' => Run::QUEUED,
            'brief' => $message->body,
        ]);
        BudgetGuard::recordRun($agent);
        Audit::record('run.created', ['actor' => $author, 'run' => $run, 'subject' => $run, 'inputs' => ['trigger_message_id' => $message->id]]);

        // Manager → report hand-off card.
        if ($author->isAgent() && $agent->manager_member_id === $author->id) {
            app(MessagePoster::class)->handoffCard($run, $message);
        }

        return $this->deliver($run);
    }

    /**
     * Wake a manager agent for an escalation from one of its reports. Returns null when the manager
     * can't take it (paused, over budget), so the caller falls back to the invoker's inbox.
     */
    public function escalateTo(Agent $manager, Message $message, Run $from): ?Run
    {
        if ($manager->status === 'paused' || BudgetGuard::runDenial($manager) || ! $message->channel->hasMember($manager->member)) {
            return null;
        }
        $run = Run::create([
            'agent_id' => $manager->id,
            'channel_id' => $message->channel_id,
            'thread_id' => $message->thread_id,
            'trigger_message_id' => $message->id,
            'invoker_user_id' => $from->invoker_user_id,
            'parent_run_id' => $from->id,
            'depth' => max(0, $from->depth - 1),
            'status' => Run::QUEUED,
            'brief' => $message->body,
        ]);
        BudgetGuard::recordRun($manager);
        $message->mentions()->where('member_id', $manager->member_id)->update(['run_id' => $run->id, 'outcome' => MessageMention::WOKEN]);
        Audit::record('run.created', ['actor' => $from->agent, 'run' => $run, 'subject' => $run, 'inputs' => ['escalation_from_run_id' => $from->id]]);
        $this->deliver($run);

        return $run;
    }

    /** @return array{0: string, 1: Run, 2: string|null} */
    public function deliver(Run $run): array
    {
        $agent = $run->agent;
        if (LoopGuard::concurrencyFull($agent)) {
            return [MessageMention::WOKEN, $run, "{$agent->member->name} is busy; this is queued."];
        }
        if ($agent->isNative()) {
            $this->runs->start($run);
            RunNativeAgent::dispatch($run->id);

            return [MessageMention::WOKEN, $run, null];
        }
        if ($agent->isReachable()) {
            AgentWoken::dispatch($run);

            return [MessageMention::WOKEN, $run, null];
        }

        return [MessageMention::QUEUED_OFFLINE, $run, "{$agent->member->name} is offline; the mention will be delivered when it next connects."];
    }

    /** After a run finishes, start the next queued run for a native agent. */
    public function drainQueue(Agent $agent): void
    {
        if (! $agent->isNative() || LoopGuard::concurrencyFull($agent)) {
            return;
        }
        $next = $agent->runs()->where('status', Run::QUEUED)->oldest('id')->first();
        if ($next) {
            $this->deliver($next);
        }
    }

    public function pauseThread(Thread $thread, ?Run $run, string $reason): void
    {
        $thread->update(['paused_at' => now(), 'paused_reason' => $reason]);
        app(ApprovalService::class)->request([
            'kind' => Approval::PAUSED_THREAD,
            'run' => $run,
            'thread_id' => $thread->id,
            'channel_id' => $thread->channel_id,
            'title' => 'Thread paused',
            'action_summary' => 'Resume lets the agents continue in this thread.',
            'reason' => $reason,
            'payload' => ['thread_id' => $thread->id],
        ]);
        Audit::record('thread.paused', ['run' => $run, 'subject' => $thread, 'inputs' => ['reason' => $reason]]);
    }

    /** A top-level message that wakes an agent opens a thread under itself. */
    public function threadFor(Message $message): Thread
    {
        $thread = Thread::firstOrCreate(
            ['root_message_id' => $message->id],
            ['channel_id' => $message->channel_id, 'last_activity_at' => now()],
        );
        $message->setRelation('replies', $thread);

        return $thread;
    }
}
