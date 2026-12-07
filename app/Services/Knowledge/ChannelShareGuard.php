<?php

namespace App\Services\Knowledge;

use App\Models\Approval;
use App\Models\KbGrant;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\User;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use App\Services\Governance\Notifier;
use App\Services\Messaging\MessagePoster;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Channel-sharing check. Before an agent's message reaches a channel, find the KBs it drew on and make
 * sure the KB allows quoting and that every human and agent in the channel can read it; otherwise the
 * message is held and the run's invoker (or the owner, for "quoting disabled") decides.
 *
 * KB sources of a message:
 *   - message.meta.kb_sources: list of KB ids (or slugs) set explicitly by the native runner / agent API;
 *   - run steps whose detail has kb_id (recorded by KnowledgeService::search/readItem when a run is passed).
 *     The agent's own memory KB is ignored for this automatic detection (list it in kb_sources to hold).
 */
class ChannelShareGuard
{
    /** @return array<string,mixed>|null the value stored in message.meta.held, or null to let it through */
    public static function check(Message $message, ?Run $run = null): ?array
    {
        $message->loadMissing('author.agent', 'channel.members');
        if (! $message->author?->isAgent() || $message->kind !== Message::KIND_TEXT) {
            return null;
        }
        $run ??= $message->run;
        $kbs = self::sources($message, $run);
        if ($kbs->isEmpty()) {
            return null;
        }

        $noQuote = $kbs->filter(fn (KnowledgeBase $kb) => ! $kb->allow_quoting);
        $lacking = [];
        foreach ($message->channel->members as $member) {
            if ($member->id === $message->author_member_id || ($member->isHuman() && ($member->user?->isRemoved() ?? false))) {
                continue;
            }
            $missing = $kbs->filter(fn (KnowledgeBase $kb) => KbAccess::effective($member, $kb) === null);
            if ($missing->isNotEmpty()) {
                $lacking[] = ['member' => $member, 'kb_ids' => $missing->pluck('id')->all()];
            }
        }
        if ($noQuote->isEmpty() && $lacking === []) {
            return null;
        }

        $kind = $noQuote->isNotEmpty() ? 'quoting' : 'access';
        $approver = $kind === 'quoting' ? (User::owner() ?? ApprovalService::approverFor($run)) : ApprovalService::approverFor($run);
        $kbNames = $kbs->pluck('name')->implode(', ');
        $channelName = $message->channel->isDm() ? 'this conversation' : '#'.$message->channel->name;
        $names = collect($lacking)->map(fn ($l) => $l['member']->name)->implode(', ');
        $authorName = $message->author->name;

        $reason = $kind === 'quoting'
            ? "{$noQuote->pluck('name')->implode(', ')} doesn't allow agents to quote it in channels."
            : (count($lacking) === 1
                ? "The reply quotes {$kbNames}. {$names} can't see it."
                : 'The reply quotes '.$kbNames.'. '.count($lacking)." members of {$channelName} can't see it: {$names}.");

        $cards = collect($lacking)->map(fn ($l) => $l['member']->toCard() + ['lacks_kb_ids' => $l['kb_ids']])->all();
        $approval = app(ApprovalService::class)->request([
            'kind' => Approval::KB_SHARE,
            'title' => "{$authorName}'s reply is held",
            'action_summary' => "Post {$authorName}'s reply in {$channelName}. It quotes {$kbNames}".($lacking ? " which {$names} can't access." : '.'),
            'reason' => $reason,
            'approver' => $approver,
            'run' => $run,
            'agent_id' => $message->author->agent?->id,
            'channel_id' => $message->channel_id,
            'thread_id' => $message->thread_id,
            'requested_by_member_id' => $message->author_member_id,
            'payload' => [
                'message_id' => $message->id,
                'kb_ids' => $kbs->pluck('id')->all(),
                'member_ids' => collect($lacking)->map(fn ($l) => $l['member']->id)->all(),
                'kind' => $kind,
            ],
        ]);

        return [
            'reason' => $reason,
            'kind' => $kind,
            'kb_ids' => $kbs->pluck('id')->all(),
            'kbs' => $kbs->map(fn ($kb) => ['id' => $kb->id, 'name' => $kb->name, 'slug' => $kb->slug])->values()->all(),
            'members_without_access' => $cards,
            'approval_id' => $approval->id,
            'approver_user_id' => $approver->id,
        ];
    }

    /** @return \Illuminate\Support\Collection<int, KnowledgeBase> */
    public static function sources(Message $message, ?Run $run): \Illuminate\Support\Collection
    {
        $ids = [];
        $slugs = [];
        foreach ((array) ($message->meta['kb_sources'] ?? []) as $source) {
            if (is_numeric($source)) {
                $ids[] = (int) $source;
            } elseif (is_string($source) && $source !== '') {
                $slugs[] = $source;
            }
        }
        $auto = [];
        if ($run) {
            foreach ($run->steps()->get(['detail']) as $step) {
                $kbId = $step->detail['kb_id'] ?? null;
                if (is_numeric($kbId)) {
                    $auto[] = (int) $kbId;
                }
            }
        }
        $explicit = KnowledgeBase::query()->where(fn ($q) => $q->whereIn('id', $ids ?: [0])->orWhereIn('slug', $slugs ?: ['']))->get();
        $autoKbs = $auto === [] ? collect() : KnowledgeBase::query()->whereIn('id', array_unique($auto))->whereNull('memory_agent_id')->get();

        return $explicit->concat($autoKbs)->unique('id')->values();
    }

    /** May this user decide the held message's approval? */
    public static function canDecide(Approval $approval, User $by): bool
    {
        if ($by->isRemoved() || $by->isGuest()) {
            return false;
        }
        if (($approval->payload['kind'] ?? 'access') === 'quoting') {
            return $by->isOwner();
        }

        return $by->isOwner() || $by->id === $approval->approver_user_id;
    }

    /** Hide the held content from everyone except the people who decide. @param array<string,mixed> $payload */
    public static function redact(array $payload, ?User $viewer): array
    {
        if (($payload['status'] ?? null) !== Message::STATUS_HELD) {
            return $payload;
        }
        $held = (array) ($payload['meta']['held'] ?? []);
        if ($viewer && ($viewer->isOwner() || $viewer->id === ($held['approver_user_id'] ?? null))) {
            return $payload;
        }
        $payload['body'] = '';
        $payload['meta'] = ['held' => ['waiting' => true]];

        return $payload;
    }

    // ---- approval handlers (registered in KnowledgeServiceProvider) -----------------------------

    /** KB_ACCESS: approve creates or upgrades the grant (payload.access, or extra['access'] merged by decide()). */
    public static function handleAccess(Approval $approval, string $decision, User $by): void
    {
        $payload = $approval->payload ?? [];
        $kb = KnowledgeBase::find($payload['knowledge_base_id'] ?? 0);
        $member = Member::find($payload['member_id'] ?? 0);
        if (in_array($decision, ['deny', 'cancel'], true)) {
            Audit::record('kb.access_denied', ['actor' => $by, 'subject' => $kb, 'inputs' => ['member_id' => $member?->id, 'access' => $payload['access'] ?? null]]);

            return;
        }
        if (! $by->isOwner()) {
            self::revert($approval);
            throw new AuthorizationException('Only the owner can grant knowledge base access.');
        }
        if (! $kb || ! $member || $kb->isMemory()) {
            return;
        }
        $access = ($payload['access'] ?? 'read') === 'write' ? 'write' : 'read';
        self::grant($kb, $member, $access, $by, ['via' => 'access_request', 'approval_id' => $approval->id]);
    }

    /** KB_SHARE: post_anyway | grant | cancel (deny). */
    public static function handleShare(Approval $approval, string $decision, User $by): void
    {
        $message = Message::withTrashed()->find($approval->payload['message_id'] ?? 0);
        if (! $message || $message->status !== Message::STATUS_HELD) {
            return;
        }
        $payload = $approval->payload ?? [];
        $kbIds = $payload['kb_ids'] ?? [];

        if (! self::canDecide($approval, $by)) {
            self::revert($approval);
            throw new AuthorizationException('You can\'t decide this held message.');
        }
        $decision = match ($decision) {
            'approve' => 'post_anyway',
            'deny' => 'cancel',
            default => $decision,
        };

        if ($decision === 'grant') {
            $kbs = KnowledgeBase::query()->whereIn('id', $kbIds)->get();
            $byMember = $by->ensureMember();
            $allowed = ($payload['kind'] ?? 'access') !== 'quoting'
                && $kbs->every(fn ($kb) => KbAccess::effective($byMember, $kb) !== null);
            if (! $allowed) {
                self::revert($approval);
                throw new AuthorizationException('You can only grant access to knowledge bases you can read yourself.');
            }
            $selected = array_values(array_intersect($payload['selected_member_ids'] ?? $payload['member_ids'] ?? [], $payload['member_ids'] ?? []));
            foreach (Member::query()->whereIn('id', $selected)->get() as $member) {
                foreach ($kbs as $kb) {
                    self::grant($kb, $member, 'read', $by, ['via' => 'channel_share', 'approval_id' => $approval->id], notifyOwner: true);
                }
            }
        }

        $meta = $message->meta ?? [];
        $meta['held'] = array_merge((array) ($meta['held'] ?? []), ['resolved' => $decision, 'resolved_by_user_id' => $by->id]);
        $message->forceFill(['meta' => $meta])->save();
        Audit::record('kb.share_decided', [
            'actor' => $by, 'run' => $message->run, 'subject' => $message,
            'inputs' => ['decision' => $decision, 'kb_ids' => $kbIds, 'approval_id' => $approval->id],
        ]);

        if ($decision === 'cancel') {
            $author = $message->author;
            $message->delete();
            app(MessagePoster::class)->post($author, $message->channel, $message->thread, "A reply from {$author->name} was cancelled because it drew on a knowledge base that not everyone here can access.", [
                'kind' => Message::KIND_SYSTEM, 'skip_hold' => true, 'wake' => false, 'meta' => ['kb_held_cancelled' => true],
            ]);

            return;
        }
        app(MessagePoster::class)->release($message, $message->run);
    }

    /** Create a read/write grant; never downgrades an existing grant. */
    public static function grant(KnowledgeBase $kb, Member $member, string $access, User $by, array $inputs = [], bool $notifyOwner = false): KbGrant
    {
        $grant = KbGrant::query()->where('knowledge_base_id', $kb->id)->where('member_id', $member->id)->first();
        if ($grant) {
            if ($access === 'write' && $grant->access !== 'write') {
                $grant->update(['access' => 'write', 'granted_by_user_id' => $by->id]);
            } else {
                return $grant;
            }
        } else {
            $grant = KbGrant::create(['knowledge_base_id' => $kb->id, 'member_id' => $member->id, 'access' => $access, 'granted_by_user_id' => $by->id]);
        }
        Audit::record('kb.grant', [
            'actor' => $by, 'subject' => $kb,
            'inputs' => ['member_id' => $member->id, 'member' => $member->name, 'access' => $access] + $inputs,
        ]);
        if ($notifyOwner && ($owner = User::owner()) && $owner->id !== $by->id) {
            app(Notifier::class)->notify($owner, "{$by->name} gave {$member->name} {$access} access to {$kb->name}");
        }

        return $grant;
    }

    protected static function revert(Approval $approval): void
    {
        $approval->update(['status' => Approval::PENDING, 'decision' => null, 'decided_by_user_id' => null, 'decided_at' => null]);
    }
}
