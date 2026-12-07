<?php

namespace App\Services\Messaging;

use App\Events\MessagePosted;
use App\Models\Channel;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\Thread;
use App\Services\Governance\Audit;
use App\Services\Governance\BudgetGuard;
use App\Services\Orchestration\RunManager;
use App\Services\Orchestration\WakeDispatcher;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The single path for every post — human, agent, system. Parses @mentions, keeps thread counters,
 * enforces post budgets, logs to the audit trail, broadcasts over Reverb and dispatches wakes.
 */
class MessagePoster
{
    /** Hook to hold a post before it reaches the channel (KB channel-sharing check). Returns a held reason or null. */
    protected static ?\Closure $holdCheck = null;

    public static function holdUsing(?\Closure $check): void
    {
        static::$holdCheck = $check;
    }

    /**
     * @param  array{kind?: string, status?: string, meta?: array, run?: Run|null, on_behalf_of_user_id?: int|null, count_action?: bool, wake?: bool, skip_hold?: bool}  $options
     */
    public function post(Member $author, Channel $channel, ?Thread $thread, string $body, array $options = []): Message
    {
        $run = $options['run'] ?? null;
        $agent = $author->isAgent() ? $author->agent : null;

        if ($thread?->isPaused() && $author->isAgent()) {
            throw new RuntimeException('This thread is paused until a human resumes it.');
        }
        if ($agent && ($options['kind'] ?? Message::KIND_TEXT) === Message::KIND_TEXT) {
            if ($denial = BudgetGuard::postDenial($agent)) {
                throw new RuntimeException($denial);
            }
            if ($run && ($options['count_action'] ?? true) && ! app(RunManager::class)->action($run, 'post')) {
                throw new RuntimeException('Run stopped: workspace action limit reached.');
            }
        }

        $message = DB::transaction(function () use ($author, $channel, $thread, $body, $options, $run) {
            $message = Message::create([
                'channel_id' => $channel->id,
                'thread_id' => $thread?->id,
                'author_member_id' => $author->id,
                'on_behalf_of_user_id' => $options['on_behalf_of_user_id'] ?? null,
                'run_id' => $run?->id,
                'kind' => $options['kind'] ?? Message::KIND_TEXT,
                'status' => $options['status'] ?? Message::STATUS_SENT,
                'body' => $body,
                'meta' => $options['meta'] ?? null,
            ]);
            foreach ($this->parseMentions($body, $channel) as $memberId) {
                $message->mentions()->create(['member_id' => $memberId]);
            }

            return $message;
        });

        if ($message->status === Message::STATUS_SENT && empty($options['skip_hold']) && static::$holdCheck
            && ($held = (static::$holdCheck)($message, $run))) {
            $message->update(['status' => Message::STATUS_HELD, 'meta' => array_merge($message->meta ?? [], ['held' => is_string($held) ? ['reason' => $held] : $held])]);
        }

        if ($message->status === Message::STATUS_SENT) {
            $this->afterSent($message, $run, $options);
        }

        return $message;
    }

    /** Publish a draft or held message. */
    public function release(Message $message, ?Run $run = null): Message
    {
        $message->update(['status' => Message::STATUS_SENT, 'created_at' => now()]);
        $this->afterSent($message, $run ?? $message->run, []);

        return $message;
    }

    protected function afterSent(Message $message, ?Run $run, array $options): void
    {
        $author = $message->author;
        $agent = $author->isAgent() ? $author->agent : null;
        if ($message->thread_id) {
            $thread = $message->thread;
            $updates = ['last_activity_at' => now()];
            if ($author->isHuman()) {
                $updates['agent_turns_since_human'] = 0;
            } elseif ($message->kind === Message::KIND_TEXT) {
                $updates['agent_turns_since_human'] = $thread->agent_turns_since_human + 1;
            }
            $thread->update($updates);
            if ($thread->root_message_id) {
                Message::whereKey($thread->root_message_id)->increment('reply_count');
            }
        }
        if ($agent && $message->kind === Message::KIND_TEXT) {
            BudgetGuard::recordPost($agent);
        }
        if ($run && $message->kind === Message::KIND_TEXT) {
            app(RunManager::class)->step($run, 'action', 'Posted in #'.$message->channel->name, ['message_id' => $message->id]);
        }
        Audit::record('message.posted', [
            'actor' => $author, 'run' => $run, 'subject' => $message,
            'invoker' => $author->isHuman() ? $author->user : $run?->invoker_user_id,
            'inputs' => ['channel_id' => $message->channel_id, 'thread_id' => $message->thread_id, 'on_behalf_of' => $message->on_behalf_of_user_id],
        ]);
        MessagePosted::dispatch($message);
        if ($options['wake'] ?? true) {
            app(WakeDispatcher::class)->handle($message, ['run' => $run]);
        }
        app(SideThreadMover::class)->maybeMove($message);
    }

    /** Hand-off card: who delegated, to whom, and the originating request. */
    public function handoffCard(Run $run, Message $trigger): Message
    {
        $origin = $run->parent;
        while ($origin?->parent) {
            $origin = $origin->parent;
        }

        return $this->post($trigger->author, $trigger->channel, $run->thread, $trigger->body, [
            'kind' => Message::KIND_HANDOFF,
            'wake' => false,
            'skip_hold' => true,
            'meta' => [
                'from_member_id' => $trigger->author_member_id,
                'to_member_id' => $run->agent->member_id,
                'run_id' => $run->id,
                'depth' => $run->depth,
                'origin_message_id' => $origin?->trigger_message_id ?? $trigger->id,
                'origin_excerpt' => mb_substr((string) ($origin?->triggerMessage?->body ?? $trigger->body), 0, 200),
            ],
        ]);
    }

    /** @return list<int> member ids mentioned by @handle that belong to the channel (or are agents in it). */
    public function parseMentions(string $body, Channel $channel): array
    {
        preg_match_all('/(?<![\w@])@([a-z0-9][a-z0-9_\-\.]{0,63})/i', $body, $m);
        if (empty($m[1])) {
            return [];
        }
        $handles = array_unique(array_map(fn ($h) => strtolower(rtrim($h, '.')), $m[1]));

        return Member::whereIn('handle', $handles)->pluck('id')->all();
    }
}
