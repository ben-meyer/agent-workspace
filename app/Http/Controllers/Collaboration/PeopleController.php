<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Channel;
use App\Models\Invitation;
use App\Models\Message;
use App\Models\User;
use App\Services\Collaboration\ThreadPresenter;
use App\Services\Governance\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PeopleController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_if($user->isGuest(), 403);
        $me = $user->ensureMember();

        $people = User::query()->whereNull('removed_at')->with('member')->orderByRaw("case role when 'owner' then 0 when 'member' then 1 else 2 end")->orderBy('name')->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'member' => $u->member?->toCard(),
                'name' => $u->name,
                'email' => $user->isOwner() ? $u->email : null,
                'role' => $u->role,
                'can_build_agents' => (bool) $u->can_build_agents,
                'joined_at' => $u->created_at?->toIso8601String(),
                'last_login_at' => $u->last_login_at?->toIso8601String(),
                'is_me' => $u->id === $user->id,
            ]);

        $invitations = Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->when(! $user->isOwner(), fn ($q) => $q->where('invited_by_user_id', $user->id))
            ->with('inviter')->latest()->get()->map(fn (Invitation $i) => [
                'id' => $i->id, 'email' => $i->email, 'role' => $i->role, 'channel_ids' => $i->channel_ids,
                'invited_by' => $i->inviter?->name, 'expires_at' => $i->expires_at->toIso8601String(),
            ]);

        // Channels an invitation may target: all of them for the owner, the inviter's own for members.
        $channels = Channel::query()->where('kind', Channel::KIND_CHANNEL)->whereNull('archived_at')
            ->when(! $user->isOwner(), fn ($q) => $q->forMember($me))->orderBy('name')->get(['id', 'name', 'visibility']);

        return Inertia::render('people/index', [
            'people' => $people,
            'invitations' => $invitations,
            'channels' => $channels,
            'can_invite' => true,
            'can_invite_members' => $user->isOwner(),
            'can_manage' => $user->isOwner(),
            'agents_count' => Agent::query()->count(),
            'on_behalf_count' => Message::query()->where('on_behalf_of_user_id', $user->id)->count(),
        ]);
    }

    /** Humans link to the People list. */
    public function show(User $user)
    {
        return redirect('/people#user-'.$user->id);
    }

    public function update(Request $request, User $person): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor->isOwner(), 403);
        abort_if($person->isOwner() || $person->id === $actor->id, 422, 'You cannot change the owner.');
        $data = $request->validate([
            'role' => ['sometimes', Rule::in([User::MEMBER, User::GUEST])],
            'can_build_agents' => ['sometimes', 'boolean'],
        ]);
        $before = $person->only(['role', 'can_build_agents']);
        if (($data['role'] ?? $person->role) === User::GUEST) {
            $data['can_build_agents'] = false;
        }
        $person->forceFill($data)->save();
        Audit::record('user.updated', ['actor' => $actor, 'subject' => $person, 'inputs' => $before, 'outputs' => $person->only(['role', 'can_build_agents'])]);

        return back();
    }

    /** Remove a human: sessions end at once, personal agents lose their tokens. */
    public function destroy(Request $request, User $person): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor->isOwner(), 403);
        abort_if($person->isOwner() || $person->id === $actor->id, 422, 'You cannot remove the owner.');

        DB::transaction(function () use ($person) {
            $person->forceFill(['removed_at' => now(), 'remember_token' => null])->save();
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $person->id)->delete();
            }
            foreach ($person->personalAgents()->get() as $agent) {
                $agent->tokens()->delete();
                $agent->update(['status' => 'paused', 'paused_reason' => "{$person->name} was removed from the workspace."]);
            }
            if ($person->member_id) {
                DB::table('channel_members')->where('member_id', $person->member_id)->delete();
            }
            $person->pushSubscriptions()->delete();
        });
        Audit::record('user.removed', ['actor' => $actor, 'subject' => $person, 'inputs' => ['email' => $person->email]]);

        return back();
    }

    /** Messages personal agents posted on the viewer's behalf. */
    public function onBehalf(Request $request): Response
    {
        $user = $request->user();
        $messages = Message::query()->where('on_behalf_of_user_id', $user->id)->with('channel')
            ->latest('id')->paginate(30)->through(function (Message $m) use ($user) {
                return ThreadPresenter::message($m, $user) + ['channel_name' => $m->channel?->isDm() ? 'Direct message' : '#'.$m->channel?->name];
            });

        return Inertia::render('people/on-behalf', ['messages' => $messages]);
    }
}
