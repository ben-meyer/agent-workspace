<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\Thread;
use App\Services\Collaboration\ThreadPresenter;
use App\Services\Governance\Access;
use App\Services\Governance\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ChannelController extends Controller
{
    /** Browse open channels (and the viewer's private ones). */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $me = $user->ensureMember();
        $channels = Channel::query()->where('kind', Channel::KIND_CHANNEL)->whereNull('archived_at')
            ->withCount('members')->orderBy('name')->get()
            ->filter(fn (Channel $c) => Access::canSeeChannel($me, $c))
            ->map(fn (Channel $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'topic' => $c->topic,
                'visibility' => $c->visibility,
                'members_count' => $c->members_count,
                'joined' => $c->hasMember($me),
            ])->values();

        return Inertia::render('channels/index', [
            'channels' => $channels,
            'can_create' => ! $user->isGuest(),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_if($request->user()->isGuest(), 403);

        return Inertia::render('channels/create');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->isGuest(), 403, 'Guests cannot create channels.');
        $me = $user->ensureMember();
        $request->merge(['name' => Str::slug((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('channels', 'name')->where('kind', Channel::KIND_CHANNEL)],
            'topic' => ['nullable', 'string', 'max:255'],
            'visibility' => ['required', Rule::in(['open', 'private'])],
        ]);
        $channel = Channel::create($data + ['kind' => Channel::KIND_CHANNEL, 'created_by_member_id' => $me->id]);
        $channel->members()->attach($me->id, ['added_by_member_id' => $me->id, 'last_read_at' => now()]);
        Audit::record('channel.created', ['actor' => $user, 'subject' => $channel, 'inputs' => ['name' => $channel->name, 'visibility' => $channel->visibility]]);

        return to_route('channels.show', $channel);
    }

    public function show(Request $request, Channel $channel): Response
    {
        return $this->render($request, $channel, null);
    }

    public function thread(Request $request, Channel $channel, Thread $thread): Response
    {
        abort_unless($thread->channel_id === $channel->id, 404);

        return $this->render($request, $channel, $thread);
    }

    protected function render(Request $request, Channel $channel, ?Thread $thread): Response
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_unless(Access::canSeeChannel($me, $channel), 404);

        $isMember = $channel->hasMember($me);
        if ($isMember) {
            $channel->members()->updateExistingPivot($me->id, ['last_read_at' => now()]);
        }

        if ($thread) {
            $root = $thread->root_message_id ? Message::query()->whereKey($thread->root_message_id)->first() : null;
            $replies = ThreadPresenter::visibleScope(Message::query()->where('thread_id', $thread->id), $user)
                ->orderByDesc('id')->limit(300)->get()->reverse()->values();
            $messages = collect([$root])->filter()->concat($replies);
            $runs = $thread->runs()->with('agent')->orderBy('id')->get();
        } else {
            $messages = ThreadPresenter::visibleScope(
                Message::query()->where('channel_id', $channel->id)->whereNull('thread_id'), $user,
            )->orderByDesc('id')->limit(ThreadPresenter::PAGE_SIZE)->get()->reverse()->values();
            $runs = collect();
        }

        $active = Run::query()->where('channel_id', $channel->id)->whereIn('status', Run::ACTIVE)->whereNotNull('thread_id')->with('agent')->get();
        $focus = $thread ? ($runs->filter(fn (Run $r) => $r->isActive())->last() ?? $runs->last()) : null;

        $canSeeAdd = ! $channel->isDm() && ! $user->isGuest() && $isMember;

        return Inertia::render('channels/show', [
            'channel' => ThreadPresenter::channel($channel, $me, $user),
            'members' => ThreadPresenter::members($channel),
            'addable' => $canSeeAdd || $user->isOwner() ? ThreadPresenter::addable($channel, $user) : [],
            'thread' => $thread ? ThreadPresenter::thread($thread) : null,
            'messages' => ThreadPresenter::messages($messages, $user),
            'runs' => $runs->map(fn (Run $r) => ThreadPresenter::run($r))->values(),
            'active_threads' => $active->groupBy('thread_id')->map(fn ($g) => $g->map(fn (Run $r) => $r->agent->member_id)->unique()->values())->all(),
            'focus_run' => $focus ? ThreadPresenter::focusRun($focus, $user, $channel) : null,
            'me' => ['member_id' => $me->id, 'user_id' => $user->id],
        ]);
    }

    public function join(Request $request, Channel $channel): RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_unless(! $user->isGuest() && $channel->kind === Channel::KIND_CHANNEL && $channel->visibility === 'open' && ! $channel->archived_at, 403);
        if (! $channel->hasMember($me)) {
            $channel->members()->attach($me->id, ['added_by_member_id' => $me->id, 'last_read_at' => now()]);
            Audit::record('channel.joined', ['actor' => $user, 'subject' => $channel]);
        }

        return to_route('channels.show', $channel);
    }

    public function leave(Request $request, Channel $channel): RedirectResponse
    {
        $me = $request->user()->ensureMember();
        abort_if($channel->isDm(), 403, 'You cannot leave a direct message.');
        if ($channel->hasMember($me)) {
            $channel->members()->detach($me->id);
            Audit::record('channel.left', ['actor' => $request->user(), 'subject' => $channel]);
        }

        return to_route('channels.index');
    }

    public function archive(Request $request, Channel $channel): RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_if($channel->isDm(), 403);
        abort_unless($user->isOwner() || $channel->created_by_member_id === $me->id, 403, 'Only the owner or the channel creator can archive it.');
        $channel->update(['archived_at' => now()]);
        Audit::record('channel.archived', ['actor' => $user, 'subject' => $channel]);

        return to_route('channels.index');
    }

    public function update(Request $request, Channel $channel): RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_unless($channel->hasMember($me) && ! $user->isGuest() && ! $channel->isDm(), 403);
        $data = $request->validate(['topic' => ['nullable', 'string', 'max:255']]);
        $channel->update($data);
        Audit::record('channel.updated', ['actor' => $user, 'subject' => $channel, 'inputs' => $data]);

        return back();
    }

    public function addMember(Request $request, Channel $channel): RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_if($channel->isDm() || $user->isGuest(), 403, 'You cannot add people to this channel.');
        abort_unless($channel->hasMember($me) || $user->isOwner(), 403);
        $data = $request->validate(['member_id' => ['required', 'integer', 'exists:members,id']]);
        $member = Member::with(['agent', 'user'])->findOrFail($data['member_id']);

        if ($member->isAgent()) {
            $agent = $member->agent;
            abort_unless($agent, 422, 'Unknown agent.');
            abort_if($agent->isPersonal() && ! $user->isOwner() && $agent->principal_user_id !== $user->id, 403, 'Only the principal can add a personal agent.');
        } else {
            abort_if(! $member->user || $member->user->isRemoved(), 422, 'That person is no longer in the workspace.');
        }
        if (! $channel->hasMember($member)) {
            $channel->members()->attach($member->id, ['added_by_member_id' => $me->id]);
            Audit::record('channel.member_added', ['actor' => $user, 'subject' => $channel, 'inputs' => ['member_id' => $member->id, 'kind' => $member->kind]]);
        }

        return back();
    }

    public function removeMember(Request $request, Channel $channel, Member $member): RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_if($channel->isDm(), 403);
        $allowed = $member->id === $me->id || $user->isOwner() || $channel->created_by_member_id === $me->id;
        abort_unless($allowed, 403, 'Only the owner or the channel creator can remove others.');
        if ($channel->hasMember($member)) {
            $channel->members()->detach($member->id);
            Audit::record('channel.member_removed', ['actor' => $user, 'subject' => $channel, 'inputs' => ['member_id' => $member->id]]);
        }

        return $member->id === $me->id ? to_route('channels.index') : back();
    }

    public function read(Request $request, Channel $channel)
    {
        $me = $request->user()->ensureMember();
        if ($channel->hasMember($me)) {
            $channel->members()->updateExistingPivot($me->id, ['last_read_at' => now()]);
        }

        return response()->noContent();
    }
}
