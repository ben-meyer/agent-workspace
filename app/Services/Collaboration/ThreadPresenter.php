<?php

namespace App\Services\Collaboration;

use App\Models\Approval;
use App\Models\Channel;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\Thread;
use App\Models\User;
use App\Services\Governance\Access;
use App\Services\Governance\BudgetGuard;
use App\Services\Knowledge\ChannelShareGuard;
use App\Services\Knowledge\KbAccess;
use App\Services\Orchestration\LoopGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Shapes channel, thread and run data for the thread screen (Inertia props and JSON responses).
 */
class ThreadPresenter
{
    public const PAGE_SIZE = 100;

    /** Messages a viewer may see: sent, their own drafts, and held placeholders. */
    public static function visibleScope(Builder $q, User $viewer): Builder
    {
        return $q->where(function (Builder $w) use ($viewer) {
            $w->whereIn('status', [Message::STATUS_SENT, Message::STATUS_HELD])
                ->orWhere(fn (Builder $d) => $d->where('status', Message::STATUS_DRAFT)->where('on_behalf_of_user_id', $viewer->id));
        });
    }

    public static function message(Message $message, User $viewer): array
    {
        $message->loadMissing(['author.agent.principal', 'onBehalfOf', 'run', 'replies']);
        $payload = $message->toPayload();
        if ($message->status === Message::STATUS_HELD) {
            $invoker = $message->run?->invoker;
            $payload['held_for'] = $invoker?->name;
            $approval = Approval::find($message->meta['held']['approval_id'] ?? 0);
            $canDecide = $approval && $approval->isPending() && ChannelShareGuard::canDecide($approval, $viewer);
            if ($invoker?->id !== $viewer->id && ! $canDecide) {
                // Everyone else only learns that something is waiting; reason, KBs and members stay hidden.
                $payload['body'] = '';
                $payload['meta'] = ['held' => ['waiting' => true]];
            } elseif ($canDecide) {
                $kind = $approval->payload['kind'] ?? 'access';
                $viewerMember = $viewer->ensureMember();
                $kbs = KnowledgeBase::query()->whereIn('id', $approval->payload['kb_ids'] ?? [])->get();
                $payload['meta']['held']['can_decide'] = true;
                $payload['meta']['held']['can_grant'] = $kind !== 'quoting'
                    && $kbs->every(fn (KnowledgeBase $kb) => KbAccess::effective($viewerMember, $kb) !== null);
            }
        }

        return $payload;
    }

    /** @param  Collection<int, Message>  $messages */
    public static function messages(Collection $messages, User $viewer): array
    {
        (new EloquentCollection($messages->all()))->load(['author.agent.principal', 'onBehalfOf', 'run.invoker', 'replies']);

        return $messages->map(fn (Message $m) => self::message($m, $viewer))->values()->all();
    }

    /** Member card plus what the composer and message headers need (manager, client). */
    public static function memberInfo(Member $m): array
    {
        $m->loadMissing('agent.manager', 'agent.principal', 'user');
        $card = $m->toCard();
        $agent = $m->agent;
        $card['manager_name'] = $agent?->manager?->name;
        $card['client_label'] = $agent?->client_label;
        $card['user_id'] = $m->user?->id;
        $card['human_role'] = $m->user?->role;

        return $card;
    }

    /** @return array<int, array> */
    public static function members(Channel $channel): array
    {
        return $channel->members()->with(['agent.manager', 'agent.principal', 'user'])->orderBy('members.name')->get()
            ->map(fn (Member $m) => self::memberInfo($m))->all();
    }

    public static function channel(Channel $channel, Member $me, User $user): array
    {
        $isMember = $channel->hasMember($me);
        $isDm = $channel->isDm();
        $creator = $channel->created_by_member_id === $me->id;
        $other = $isDm ? $channel->members()->where('members.id', '!=', $me->id)->with('agent')->first() : null;

        return [
            'id' => $channel->id,
            'name' => $isDm ? ($other?->name ?? 'Direct message') : $channel->name,
            'kind' => $channel->kind,
            'visibility' => $channel->visibility,
            'topic' => $channel->topic,
            'archived' => $channel->archived_at !== null,
            'dm_member' => $other?->toCard(),
            'is_member' => $isMember,
            'can_post' => $isMember && ! $channel->archived_at,
            'can_join' => ! $isMember && ! $isDm && ! $user->isGuest() && $channel->visibility === 'open' && ! $channel->archived_at,
            'can_add_members' => $isMember && ! $isDm && ! $user->isGuest() || ($user->isOwner() && ! $isDm),
            'can_archive' => ! $isDm && ($user->isOwner() || $creator),
            'can_remove_members' => ! $isDm && ($user->isOwner() || $creator),
            'can_leave' => $isMember && ! $isDm,
        ];
    }

    /** Members and agents that can be added to a channel by the viewer. */
    public static function addable(Channel $channel, User $user): array
    {
        $existing = $channel->members()->pluck('members.id');
        $members = Member::query()->whereNotIn('id', $existing)->with(['agent.manager', 'agent.principal', 'user'])->orderBy('name')->get()
            ->filter(function (Member $m) use ($user) {
                if ($m->isHuman()) {
                    return $m->user && ! $m->user->isRemoved();
                }
                $agent = $m->agent;
                if (! $agent) {
                    return false;
                }

                // Personal agents can only be added by their principal or the owner.
                return ! $agent->isPersonal() || $user->isOwner() || $agent->principal_user_id === $user->id;
            });

        return $members->map(fn (Member $m) => self::memberInfo($m))->values()->all();
    }

    /** Run data for the folded line and the "This run" aside. */
    public static function run(Run $run): array
    {
        return $run->toSummary() + [
            'thread_id' => $run->thread_id,
            'agent_member_id' => $run->agent->member_id,
            'trigger_message_id' => $run->trigger_message_id,
            'error' => $run->error,
        ];
    }

    /** @return array<string, mixed> */
    public static function focusRun(Run $run, User $viewer, Channel $channel): array
    {
        $run->loadMissing('agent.member', 'agent.manager', 'invoker', 'thread', 'steps');
        $agent = $run->agent;
        $kbs = $run->steps->flatMap(function ($s) {
            $d = $s->detail ?? [];

            return array_filter([$d['kb'] ?? null, $d['kb_name'] ?? null, $d['knowledge_base'] ?? null, ...(array) ($d['kbs'] ?? [])], 'is_string');
        })->unique()->values()->all();
        $thread = $run->thread;

        return self::run($run) + [
            'agent' => self::memberInfo($agent->member),
            'role' => $agent->role,
            'manager_name' => $agent->manager?->name,
            'invoker_name' => $run->invoker?->name,
            'kbs_used' => $kbs,
            'runs_on' => $agent->client_label ?: 'Workspace (native)',
            'actions_limit' => min(LoopGuard::limit('actions_per_run'), max(1, $agent->per_run_action_limit ?: PHP_INT_MAX)),
            'budget' => BudgetGuard::meter($agent),
            'loop' => [
                'turns' => (int) ($thread?->agent_turns_since_human ?? 0),
                'turns_limit' => LoopGuard::limit('agent_turns_without_human'),
                'depth' => (int) $run->depth,
                'depth_limit' => LoopGuard::limit('delegation_depth'),
            ],
            'can_stop' => $run->isActive() && $channel->hasMember($viewer->member),
        ];
    }

    public static function thread(Thread $thread): array
    {
        return [
            'id' => $thread->id,
            'root_message_id' => $thread->root_message_id,
            'is_side_thread' => (bool) $thread->is_side_thread,
            'parent_thread_id' => $thread->parent_thread_id,
            'paused_at' => $thread->paused_at?->toIso8601String(),
            'paused_reason' => $thread->paused_reason,
            'agent_turns_since_human' => $thread->agent_turns_since_human,
        ];
    }

    /** True when the viewer may see anything about the channel. */
    public static function canSee(User $user, Channel $channel): bool
    {
        return $user->member && ! $user->isRemoved() && Access::canSeeChannel($user->member, $channel);
    }
}
