<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agents\StorePersonalAgentRequest;
use App\Models\Agent;
use App\Models\Channel;
use App\Services\Agents\AgentHierarchy;
use App\Services\Agents\AgentRegistrar;
use App\Services\Governance\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PersonalAgentController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $member = $user->ensureMember();

        $agents = $user->personalAgents()->with('member')->orderBy('id')->get()->map(fn (Agent $a) => [
            'id' => $a->id,
            'member' => $a->member->toCard(),
            'status' => $a->status,
            'reachability' => $a->reachability(),
            'last_seen_at' => $a->last_seen_at?->toIso8601String(),
            'scopes' => $a->scopes ?? [],
            'post_mode' => $a->post_mode,
            'wake_policy' => $a->wake_policy,
            'tokens' => $a->tokens()->count(),
            'channels' => Channel::query()->forMember($a->member_id)->where('kind', Channel::KIND_CHANNEL)->orderBy('name')->pluck('name'),
        ]);

        // Channels the person can see (never DMs, never ones they cannot open).
        $channels = Channel::query()->where('kind', Channel::KIND_CHANNEL)->whereNull('archived_at')->orderBy('name')->get(['id', 'name', 'visibility'])
            ->filter(fn (Channel $c) => Access::canSeeChannel($member, $c))
            ->map(fn (Channel $c) => ['id' => $c->id, 'name' => $c->name, 'visibility' => $c->visibility])->values();

        return Inertia::render('settings/personal-agents', [
            'agents' => $agents,
            'channels' => $channels,
            'people' => collect(AgentHierarchy::humanOptions())->reject(fn ($p) => $p['member_id'] === $member->id)->values(),
        ]);
    }

    public function store(StorePersonalAgentRequest $request, AgentRegistrar $registrar): RedirectResponse
    {
        $agent = $registrar->createPersonal($request->user(), $request->validated());

        return redirect("/agents/{$agent->id}/connection");
    }
}
