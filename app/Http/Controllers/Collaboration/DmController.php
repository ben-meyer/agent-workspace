<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Member;
use App\Services\Governance\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DmController extends Controller
{
    /** Find or create the one-to-one DM between the viewer and a single human or agent. */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        $data = $request->validate(['member_id' => ['required', 'integer', 'exists:members,id']]);
        $other = Member::with(['user', 'agent'])->findOrFail($data['member_id']);
        abort_if($other->id === $me->id, 422, 'You cannot message yourself.');
        abort_if($other->isHuman() && (! $other->user || $other->user->isRemoved()), 422, 'That person is no longer in the workspace.');
        abort_if($other->isAgent() && ! $other->agent, 422, 'Unknown agent.');
        if ($user->isGuest()) {
            // Guests only reach people and agents they share a channel with.
            $shared = Channel::query()->where('kind', Channel::KIND_CHANNEL)->forMember($me)->forMember($other)->exists();
            abort_unless($shared, 403, 'Guests can only message people in their channels.');
        }

        $channel = Channel::query()->where('kind', Channel::KIND_DM)
            ->whereHas('members', fn ($q) => $q->where('members.id', $me->id))
            ->whereHas('members', fn ($q) => $q->where('members.id', $other->id))
            ->has('members', '=', 2)->first();

        if (! $channel) {
            $ids = [$me->id, $other->id];
            sort($ids);
            $channel = Channel::create([
                'name' => 'dm-'.implode('-', $ids), 'kind' => Channel::KIND_DM, 'visibility' => 'private',
                'created_by_member_id' => $me->id,
            ]);
            $channel->members()->attach($me->id, ['added_by_member_id' => $me->id, 'last_read_at' => now()]);
            $channel->members()->attach($other->id, ['added_by_member_id' => $me->id]);
            Audit::record('dm.created', ['actor' => $user, 'subject' => $channel, 'inputs' => ['with_member_id' => $other->id]]);
        }

        return to_route('channels.show', $channel);
    }
}
