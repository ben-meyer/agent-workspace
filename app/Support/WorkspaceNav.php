<?php

namespace App\Support;

use App\Models\Channel;
use App\Models\Message;
use App\Models\User;

/**
 * Sidebar data shared on every page: inbox count, channels and DMs the user belongs to, with unread flags.
 */
class WorkspaceNav
{
    public static function for(User $user): array
    {
        $member = $user->ensureMember();
        $channels = Channel::query()->forMember($member)->whereNull('archived_at')
            ->with(['members' => fn ($q) => $q->where('members.id', '!=', $member->id)->with('agent')])
            ->orderBy('name')->get();

        $mapped = $channels->map(function (Channel $c) use ($member) {
            $lastRead = $c->members()->where('members.id', $member->id)->first()?->pivot?->last_read_at;
            $unread = Message::where('channel_id', $c->id)->whereNull('thread_id')->where('status', 'sent')
                ->where('author_member_id', '!=', $member->id)
                ->when($lastRead, fn ($q) => $q->where('created_at', '>', $lastRead))->exists();
            $other = $c->isDm() ? $c->members->first() : null;

            return [
                'id' => $c->id,
                'name' => $c->isDm() ? ($other?->name ?? 'Direct message') : $c->name,
                'kind' => $c->kind,
                'unread' => $unread,
                'dm_member' => $other?->toCard(),
            ];
        });

        return [
            'pending_approvals' => $user->approvals()->where('status', 'pending')->count(),
            'channels' => $mapped->where('kind', Channel::KIND_CHANNEL)->values(),
            'dms' => $mapped->where('kind', Channel::KIND_DM)->values(),
        ];
    }
}
