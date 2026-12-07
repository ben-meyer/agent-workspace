<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\User;
use App\Services\Governance\Access;

/**
 * Effective KB access: Access::kbAccess plus the owner's implicit management access. The owner
 * grants and revokes access to every KB, so (like the spec's "Ben sees everything") they can open
 * any non-memory KB; agent memory KBs are read-only to them (already handled by Access::kbAccess).
 */
class KbAccess
{
    public static function effective(Member $member, KnowledgeBase $kb): ?string
    {
        $access = Access::kbAccess($member, $kb);
        if ($access === null && ! $kb->isMemory() && $member->isHuman() && $member->user?->isOwner() && ! $member->user->isRemoved()) {
            return 'write';
        }

        return $access;
    }

    public static function forUser(User $user, KnowledgeBase $kb): ?string
    {
        if ($user->isGuest() || $user->isRemoved()) {
            return null;
        }

        return self::effective($user->ensureMember(), $kb);
    }

    /** @return list<int> */
    public static function readableIds(Member $member): array
    {
        return KnowledgeBase::query()->get()
            ->filter(fn (KnowledgeBase $kb) => self::effective($member, $kb) !== null)
            ->pluck('id')->all();
    }

    public static function canWrite(?string $access): bool
    {
        return $access === 'write';
    }
}
