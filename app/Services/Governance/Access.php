<?php

namespace App\Services\Governance;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\KbGrant;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\User;

/**
 * Central access checks shared by the web UI, the agent API and the MCP server.
 */
class Access
{
    public static function canSeeChannel(Member $member, Channel $channel): bool
    {
        if ($channel->hasMember($member)) {
            if ($member->isAgent() && $member->agent?->isPersonal()) {
                return self::personalAgentChannelAllowed($member->agent, $channel);
            }

            return true;
        }
        // Owners and members can see (and join) open channels; guests and agents only explicit ones.
        $user = $member->user;

        return $user && ! $user->isGuest() && $channel->kind === Channel::KIND_CHANNEL
            && $channel->visibility === 'open';
    }

    /** Personal agents are capped at their principal's access and optional channel list. */
    public static function personalAgentChannelAllowed(Agent $agent, Channel $channel): bool
    {
        $principal = $agent->principal;
        if (! $principal || $principal->isRemoved() || ! $principal->member) {
            return false;
        }
        if (! self::canSeeChannel($principal->member, $channel)) {
            return false;
        }
        $limit = $agent->allowed_channel_ids;

        return empty($limit) || in_array($channel->id, $limit, true);
    }

    /**
     * Can $waker wake $agent? Returns null when allowed, or a human-readable reason with who can.
     */
    public static function wakeDenial(Member $waker, Agent $agent, ?Channel $channel = null): ?string
    {
        // Managers can always wake their direct reports.
        if ($agent->manager_member_id === $waker->id) {
            return null;
        }
        if ($agent->isPersonal()) {
            if ($agent->principal?->member_id === $waker->id) {
                return null;
            }
            if ($agent->wake_policy === 'named' && $agent->wakePermissions()->where('member_id', $waker->id)->exists()) {
                return null;
            }

            return "Only {$agent->principal?->name} can wake {$agent->member->name}.";
        }
        $owner = User::owner();
        if ($owner && $owner->member_id === $waker->id) {
            return null;
        }
        if ($agent->wake_policy === 'channel' && $channel && $channel->hasMember($waker)) {
            return null;
        }
        if ($agent->wakePermissions()->where('member_id', $waker->id)->exists()) {
            return null;
        }
        $names = $agent->wakePermissions()->with('member')->get()->pluck('member.name')->filter()->implode(', ');

        return $names !== ''
            ? "{$agent->member->name} can be woken by {$names}."
            : "Nobody has been allowed to wake {$agent->member->name} yet.";
    }

    /** 'write' | 'read' | null. No inheritance; grants are per person or per agent, per KB. */
    public static function kbAccess(Member $member, KnowledgeBase $kb): ?string
    {
        if ($kb->isMemory()) {
            if ($member->agent?->id === $kb->memory_agent_id) {
                return 'write';
            }

            // Agent memory is visible (read-only) to the owner.
            return $member->user?->isOwner() ? 'read' : null;
        }
        if ($member->user?->isGuest()) {
            return null;
        }
        /** @var KbGrant|null $grant */
        $grant = $kb->grants()->where('member_id', $member->id)->first();
        if ($grant) {
            if ($member->isAgent() && $member->agent?->isPersonal()) {
                // Capped at the principal's own access.
                $principalMember = $member->agent->principal?->member;
                $cap = $principalMember ? self::kbAccess($principalMember, $kb) : null;
                if (! $cap) {
                    return null;
                }

                return $cap === 'read' ? 'read' : $grant->access;
            }

            return $grant->access;
        }

        return null;
    }

    /** IDs of KBs a member can read (used to scope search). */
    public static function readableKbIds(Member $member): array
    {
        return KnowledgeBase::query()->get()
            ->filter(fn (KnowledgeBase $kb) => self::kbAccess($member, $kb) !== null)
            ->pluck('id')->all();
    }
}
