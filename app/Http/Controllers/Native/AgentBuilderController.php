<?php

namespace App\Http\Controllers\Native;

use App\Http\Controllers\Controller;
use App\Http\Requests\Native\SaveNativeAgentRequest;
use App\Models\Agent;
use App\Models\Channel;
use App\Models\KbGrant;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\Member;
use App\Models\User;
use App\Services\Governance\Access;
use App\Services\NativeAgents\NativeAgentBuilder;
use App\Services\NativeAgents\ToolKind;
use App\Services\NativeAgents\ToolPolicies;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Native agent builder (docs/design/Builder.dc.html). */
class AgentBuilderController extends Controller
{
    public function create(Request $request): Response
    {
        $this->authorizeBuild($request->user());

        return Inertia::render('agents/builder', $this->props($request->user(), null));
    }

    public function store(SaveNativeAgentRequest $request, NativeAgentBuilder $builder): RedirectResponse
    {
        $agent = $builder->create($request->user(), $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$agent->member->name} was created. It can't be woken by anyone until you allow it."]);

        return redirect("/agents/{$agent->id}/edit");
    }

    public function edit(Request $request, Agent $agent): Response
    {
        $this->authorizeEdit($request->user(), $agent);

        return Inertia::render('agents/builder', $this->props($request->user(), $agent));
    }

    public function update(SaveNativeAgentRequest $request, Agent $agent, NativeAgentBuilder $builder): RedirectResponse
    {
        $builder->update($request->user(), $agent, $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);

        return back();
    }

    protected function authorizeBuild(User $user): void
    {
        abort_unless(! $user->isGuest() && ($user->isOwner() || $user->canBuildAgents()), 403, 'Only the owner, or people the owner allows, can build agents.');
    }

    protected function authorizeEdit(User $user, Agent $agent): void
    {
        abort_unless($agent->isNative(), 404);
        abort_unless($user->isOwner() || ($user->canBuildAgents() && $agent->created_by_user_id === $user->id), 403);
    }

    protected function props(User $user, ?Agent $agent): array
    {
        $isOwner = $user->isOwner();
        $me = $user->ensureMember();
        $eu = config('workspace_pricing.eu_providers');
        $providers = collect(config('workspace_pricing.selectable_providers'))
            ->filter(fn ($p) => config("ai.providers.{$p}"))
            ->map(fn ($p) => [
                'id' => $p,
                'label' => $p === 'greenpt' ? 'GreenPT (EU, default)' : ucfirst($p),
                'eu' => in_array($p, $eu, true),
                'default_model' => config("ai.providers.{$p}.models.text.default"),
            ])->values();
        $channels = Channel::query()->where('kind', Channel::KIND_CHANNEL)->whereNull('archived_at')->orderBy('name')->get()
            ->filter(fn (Channel $c) => Access::canSeeChannel($me, $c))->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values();
        $servers = McpServer::with('tools')->orderBy('name')->get();
        $attachedIds = $agent?->mcpServers()->pluck('mcp_servers.id')->all() ?? [];
        $policies = $agent ? $agent->toolPolicies()->pluck('policy', 'mcp_server_tool_id') : collect();

        return [
            'agent' => $agent ? $this->agentProps($agent, $policies->all(), $attachedIds) : null,
            'options' => [
                'providers' => $providers,
                'managers' => $this->managers($agent),
                'channels' => $channels,
                'members' => Member::query()->orderBy('name')->get()->reject(fn ($m) => $m->id === $agent?->member_id)
                    ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'kind' => $m->kind])->values(),
                'kbs' => KnowledgeBase::whereNull('memory_agent_id')->orderBy('name')->get(['id', 'name']),
                'mcp_servers' => $servers->map(fn (McpServer $s) => [
                    'id' => $s->id, 'name' => $s->name,
                    'tools' => $s->tools->where('review_status', '!=', 'removed')->map(fn ($t) => [
                        'id' => $t->id, 'name' => $t->name, 'description' => $t->description,
                        'previous_description' => $t->previous_description,
                        'review_status' => $t->review_status,
                        'kind' => ToolKind::label($t->name, $t->description),
                        'suggested' => ToolKind::suggestedPolicy($t->name, $t->description, $t->review_status),
                    ])->values(),
                ])->values(),
                'workspace_tools' => collect(ToolPolicies::WORKSPACE)->map(fn ($p, $n) => ['name' => $n, 'policy' => $p])->values(),
                'suggested_budget' => ['monthly_run_limit' => 100, 'monthly_post_limit' => 300, 'monthly_cost_usd' => 10, 'per_run_action_limit' => 50],
            ],
            'can' => ['grant_kbs' => $isOwner, 'manage_servers' => $isOwner],
            'owner_member_id' => User::owner()?->member_id,
        ];
    }

    protected function managers(?Agent $agent): array
    {
        $out = [];
        if ($owner = User::owner()?->member) {
            $out[] = ['member_id' => $owner->id, 'name' => $owner->name, 'kind' => 'human'];
        }
        foreach (Agent::with('member')->when($agent, fn ($q) => $q->where('id', '!=', $agent->id))->get() as $a) {
            $out[] = ['member_id' => $a->member_id, 'name' => $a->member->name, 'kind' => 'agent'];
        }

        return $out;
    }

    protected function agentProps(Agent $agent, array $policies, array $attachedIds): array
    {
        $agent->load('member', 'manager', 'wakePermissions');

        return [
            'id' => $agent->id,
            'name' => $agent->member->name,
            'handle' => $agent->member->handle,
            'avatar_color' => $agent->member->avatar_color,
            'role' => $agent->role,
            'instructions' => $agent->instructions,
            'provider' => $agent->provider ?: 'greenpt',
            'model' => $agent->model,
            'status' => $agent->status,
            'manager_member_id' => $agent->manager_member_id,
            'manager_name' => $agent->manager?->name,
            'channel_ids' => $agent->member->channels()->where('kind', Channel::KIND_CHANNEL)->pluck('channels.id')->all(),
            'wake_policy' => $agent->wake_policy === 'channel' ? 'channel' : 'named',
            'wake_member_ids' => $agent->wakePermissions->pluck('member_id')->all(),
            'kb_grants' => KbGrant::where('member_id', $agent->member_id)->whereHas('knowledgeBase', fn ($q) => $q->whereNull('memory_agent_id'))
                ->get()->map(fn ($g) => ['kb_id' => $g->knowledge_base_id, 'access' => $g->access])->values(),
            'monthly_run_limit' => $agent->monthly_run_limit,
            'monthly_post_limit' => $agent->monthly_post_limit,
            'monthly_cost_usd' => $agent->monthly_cost_limit_micros / 1_000_000,
            'per_run_action_limit' => $agent->per_run_action_limit,
            'mcp_server_ids' => $attachedIds,
            'tool_policies' => $policies,
        ];
    }
}
