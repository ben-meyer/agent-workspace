<?php

namespace App\Http\Controllers\Knowledge\Concerns;

use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Services\Knowledge\KbAccess;
use Illuminate\Http\Request;

trait ResolvesKbAccess
{
    protected function me(Request $request): Member
    {
        $user = $request->user();
        abort_if(! $user || $user->isGuest() || $user->isRemoved(), 403, 'Knowledge bases are not available to guests.');

        return $user->ensureMember();
    }

    /** 404 when the person has no access at all (don't reveal the KB), 403 when write is needed. */
    protected function kbAccessOrFail(Request $request, KnowledgeBase $kb, string $need = 'read'): string
    {
        $access = KbAccess::effective($this->me($request), $kb);
        abort_if($access === null, 404);
        abort_if($need === 'write' && $access !== 'write', 403, 'You have read-only access to this knowledge base.');

        return $access;
    }

    protected function ownerOrFail(Request $request): void
    {
        $this->me($request);
        abort_unless($request->user()->isOwner(), 403, 'Only the owner can do this.');
    }
}
