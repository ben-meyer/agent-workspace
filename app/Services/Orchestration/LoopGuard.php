<?php

namespace App\Services\Orchestration;

use App\Models\Agent;
use App\Models\Message;
use App\Models\Run;
use App\Models\Setting;
use App\Models\Thread;

/**
 * Loop and runaway limits (workspace defaults in Setting::DEFAULTS, all configurable).
 */
class LoopGuard
{
    public static function limit(string $name): int
    {
        return (int) Setting::get("limits.{$name}");
    }

    public static function depthExceeded(int $depth): bool
    {
        return $depth > self::limit('delegation_depth');
    }

    public static function concurrencyFull(Agent $agent): bool
    {
        return $agent->runs()->whereIn('status', [Run::RUNNING, Run::WAITING_APPROVAL])->count()
            >= self::limit('concurrent_runs');
    }

    public static function threadTurnsExceeded(Thread $thread): bool
    {
        return $thread->agent_turns_since_human >= self::limit('agent_turns_without_human');
    }

    /**
     * Number of consecutive alternating messages between the same two agents at the end of a thread.
     */
    public static function pairExchanges(Thread $thread): int
    {
        $recent = Message::where('thread_id', $thread->id)->where('status', Message::STATUS_SENT)
            ->latest('id')->limit(50)->with('author')->get();
        $pair = [];
        $count = 0;
        foreach ($recent as $m) {
            if (! $m->author->isAgent()) {
                break;
            }
            $pair[$m->author_member_id] = true;
            if (count($pair) > 2) {
                break;
            }
            $count++;
        }

        return count($pair) === 2 ? intdiv($count, 2) : 0;
    }

    public static function pairExceeded(Thread $thread): bool
    {
        return self::pairExchanges($thread) >= self::limit('pair_exchanges');
    }

    public static function actionsExceeded(Run $run): bool
    {
        $limit = min(self::limit('actions_per_run'), max(1, $run->agent->per_run_action_limit ?: PHP_INT_MAX));

        return $run->actions_count >= $limit;
    }
}
