<?php

namespace App\Services\Messaging;

use App\Events\MessageUpdated;
use App\Models\Message;
use App\Models\Run;
use App\Models\Setting;
use App\Models\Thread;
use App\Services\Governance\Audit;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Agent-to-agent exchanges longer than N messages (Setting limits.side_thread_after, default 2) move to a
 * side thread; the workspace posts a notice in the parent now and a summary when the exchange's runs finish
 * (SideThreadSummarizer, on the queue).
 *
 * Approach: when more than N consecutive agent-authored messages (from at least two agents, no human in
 * between) end a thread, the first message of that block stays in the parent as the side thread's root and
 * the rest move (thread_id changes). Active runs triggered by moved messages follow, so their replies land
 * in the side thread. While the exchange goes on (no human message since the notice) later agent messages
 * posted into the parent are moved into the existing side thread.
 */
class SideThreadMover
{
    /** Kinds that are chrome around the conversation and do not break or count in an exchange. */
    protected const NEUTRAL = [Message::KIND_HANDOFF, Message::KIND_RUN, Message::KIND_PROGRESS, Message::KIND_SYSTEM, Message::KIND_SUMMARY];

    public function maybeMove(Message $message): void
    {
        $message = $message->fresh();
        if (! $message || ! $message->thread_id || $message->kind !== Message::KIND_TEXT || $message->status !== Message::STATUS_SENT) {
            return;
        }
        $thread = $message->thread;
        if ($thread->is_side_thread || ! $message->author->isAgent()) {
            return;
        }
        try {
            DB::transaction(fn () => $this->move($message, $thread));
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function move(Message $message, Thread $thread): void
    {
        $block = $this->agentBlock($thread);
        $existing = $this->activeSideThread($thread);

        if ($existing) {
            if ($block->count() >= 2 && $block->pluck('author_member_id')->unique()->count() >= 2) {
                $this->moveInto($existing, collect([$message]));
            }

            return;
        }
        $limit = (int) Setting::get('limits.side_thread_after');
        if ($block->count() <= $limit || $block->pluck('author_member_id')->unique()->count() < 2) {
            return;
        }

        $root = $block->first();
        $side = Thread::create([
            'channel_id' => $thread->channel_id,
            'root_message_id' => $root->id,
            'parent_thread_id' => $thread->id,
            'is_side_thread' => true,
            'title' => 'Agents working this out',
            'agent_turns_since_human' => $block->count() - 1,
            'last_activity_at' => now(),
        ]);
        $this->moveInto($side, $block->slice(1)->values());

        // Notice in the parent, authored by the agent that opened the exchange.
        app(MessagePoster::class)->post($root->author, $thread->channel, $thread,
            'Agents are working this out in a side thread.',
            ['kind' => Message::KIND_SYSTEM, 'wake' => false, 'skip_hold' => true, 'meta' => ['side_thread_id' => $side->id]]);
        Audit::record('thread.side_created', ['subject' => $side, 'inputs' => ['parent_thread_id' => $thread->id, 'moved' => $block->count() - 1]]);
    }

    /** Consecutive agent-authored text messages at the end of the thread, oldest first. */
    protected function agentBlock(Thread $thread)
    {
        $recent = Message::query()->with('author')->where('thread_id', $thread->id)->where('status', Message::STATUS_SENT)
            ->whereNotIn('kind', self::NEUTRAL)->orderByDesc('id')->limit(30)->get();
        $block = collect();
        foreach ($recent as $m) {
            if (! $m->author->isAgent()) {
                break;
            }
            $block->prepend($m);
        }

        return $block;
    }

    /** The side thread of the exchange in progress: no human message in the parent since its notice. */
    protected function activeSideThread(Thread $thread): ?Thread
    {
        $side = $thread->sideThreads()->latest('id')->first();
        if (! $side) {
            return null;
        }
        $notice = Message::where('thread_id', $thread->id)->where('kind', Message::KIND_SYSTEM)
            ->where('meta->side_thread_id', $side->id)->orderByDesc('id')->first();
        $since = $notice?->id ?? $side->root_message_id ?? 0;
        $human = Message::query()->where('thread_id', $thread->id)->where('id', '>', $since)
            ->where('kind', Message::KIND_TEXT)->whereHas('author', fn ($q) => $q->where('kind', 'human'))->exists();

        return $human ? null : $side;
    }

    protected function moveInto(Thread $side, $messages): void
    {
        if ($messages->isEmpty()) {
            return;
        }
        $ids = $messages->pluck('id')->all();
        $parentId = $side->parent_thread_id;
        Message::whereIn('id', $ids)->update(['thread_id' => $side->id]);
        // Runs these messages triggered, and their replies, belong to the side thread now.
        Run::whereIn('trigger_message_id', $ids)->whereIn('status', Run::ACTIVE)->update(['thread_id' => $side->id]);
        Run::whereIn('id', $messages->pluck('run_id')->filter())->whereIn('status', Run::ACTIVE)->update(['thread_id' => $side->id]);

        $parent = Thread::find($parentId);
        if ($parent?->root_message_id) {
            Message::whereKey($parent->root_message_id)->where('reply_count', '>=', count($ids))->decrement('reply_count', count($ids));
        }
        if ($side->root_message_id) {
            Message::whereKey($side->root_message_id)->increment('reply_count', count($ids));
        }
        $side->update(['last_activity_at' => now()]);
        foreach (Message::whereIn('id', $ids)->get() as $m) {
            try {
                MessageUpdated::dispatch($m);
            } catch (Throwable) {
                // Broadcast is best effort.
            }
        }
    }
}
