<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agents\StoreExternalAgentRequest;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\User;
use App\Services\Agents\AgentHierarchy;
use App\Services\Agents\AgentPresenter;
use App\Services\Agents\AgentRegistrar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrgChartController extends Controller
{
    use FlashesToast;

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_if($user->isGuest(), 403, 'The org chart is for members of the workspace.');

        $pending = Approval::query()->where('status', 'pending')->whereNotNull('agent_id')
            ->when(! $user->isOwner(), fn ($q) => $q->where('approver_user_id', $user->id))
            ->selectRaw('agent_id, count(*) as c')->groupBy('agent_id')->pluck('c', 'agent_id')->all();

        $agents = Agent::query()->with(['member', 'principal', 'manager'])->orderBy('id')->get();
        $owner = User::owner();

        return Inertia::render('agents/index', [
            'owner' => $owner?->member?->toCard(),
            'agents' => $agents->map(fn (Agent $a) => AgentPresenter::node($a, $pending))->values(),
            'can' => ['manage' => $user->isOwner()],
            'manager_options' => $user->isOwner() ? AgentHierarchy::managerOptions() : [],
        ]);
    }

    public function reassign(Request $request, Agent $agent): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403);
        $data = $request->validate(['manager_member_id' => ['nullable', 'integer', 'exists:members,id']]);
        $managerId = $data['manager_member_id'] ?? null;

        if ($error = AgentHierarchy::managerError($agent, $managerId ? (int) $managerId : null)) {
            throw ValidationException::withMessages(['manager_member_id' => $error]);
        }
        AgentHierarchy::reassign($agent, $managerId ? (int) $managerId : null, $request->user());

        $this->toast("{$agent->member->name} now reports to ".($agent->fresh()->manager?->name ?? 'Ben').'.');

        return back();
    }

    public function resume(Request $request, Agent $agent): RedirectResponse
    {
        abort_unless($request->user()->isOwner(), 403);
        AgentHierarchy::resume($agent, $request->user());

        $this->toast("{$agent->member->name} is running again.");

        return back();
    }

    public function storeExternal(StoreExternalAgentRequest $request, AgentRegistrar $registrar): RedirectResponse
    {
        $agent = $registrar->createWorkspaceExternal($request->user(), $request->validated());

        return redirect("/agents/{$agent->id}/connection");
    }
}
