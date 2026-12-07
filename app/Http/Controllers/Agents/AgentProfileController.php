<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agents\UpdateAgentRequest;
use App\Models\Agent;
use App\Models\Channel;
use App\Models\User;
use App\Services\AgentApi\TokenIssuer;
use App\Services\Agents\AgentConfigurator;
use App\Services\Agents\AgentHierarchy;
use App\Services\Agents\AgentPresenter;
use App\Services\Agents\AgentRegistrar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

class AgentProfileController extends Controller
{
    use FlashesToast;

    public function show(Request $request, Agent $agent): Response
    {
        $user = $request->user();
        abort_if($user->isGuest(), 403);
        $isOwner = $user->isOwner();
        $isPrincipal = $agent->isPersonal() && $agent->principal_user_id === $user->id;

        return Inertia::render('agents/show', [
            'agent' => AgentPresenter::profile($agent, $user),
            'can' => [
                'manage' => $isOwner,
                'edit_wake' => $isOwner || $isPrincipal,
                'connection' => $agent->isExternal() && ($agent->isPersonal() ? $isPrincipal : $isOwner),
                'resume' => $isOwner && $agent->status === 'paused',
                'revoke' => $agent->isExternal() && ($isOwner || $isPrincipal),
                'delete' => $agent->isExternal() && ($isOwner || $isPrincipal),
                'edit_native' => $agent->isNative() && $isOwner,
            ],
            'manager_options' => $isOwner ? AgentHierarchy::managerOptions($agent) : [],
            'people' => ($isOwner || $isPrincipal) ? AgentHierarchy::humanOptions() : [],
            'channel_options' => $isOwner
                ? Channel::query()->where('kind', Channel::KIND_CHANNEL)->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])
                : [],
            'abilities' => Agent::ABILITIES,
        ]);
    }

    public function update(UpdateAgentRequest $request, Agent $agent, AgentConfigurator $configurator): RedirectResponse
    {
        $user = $request->user();
        $isOwner = $user->isOwner();
        $isPrincipal = $agent->isPersonal() && $agent->principal_user_id === $user->id;
        abort_unless($isOwner || $isPrincipal, 403);

        $fields = $isOwner ? AgentConfigurator::OWNER_FIELDS : AgentConfigurator::PRINCIPAL_FIELDS;
        $data = Arr::only($request->validated(), $isOwner ? array_merge($fields, ['post_mode']) : $fields);
        $configurator->update($agent, $data, $user);

        $this->toast('Saved.');

        return back();
    }

    public function revokeTokens(Request $request, Agent $agent, TokenIssuer $tokens): RedirectResponse
    {
        $this->authorizeRemoval($request->user(), $agent);
        $count = 0;
        foreach ($agent->tokens as $token) {
            $tokens->revoke($token);
            $count++;
        }

        $this->toast($count ? "Revoked {$count} token(s). {$agent->member->name} is signed out." : 'There were no tokens to revoke.');

        return back();
    }

    public function destroy(Request $request, Agent $agent, AgentRegistrar $registrar, TokenIssuer $tokens): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeRemoval($user, $agent);
        $name = $agent->member->name;
        $registrar->remove($agent, $user, $tokens);

        $this->toast("{$name} was removed.");

        return redirect($agent->principal_user_id === $user->id ? '/settings/personal-agents' : '/agents');
    }

    protected function authorizeRemoval(User $user, Agent $agent): void
    {
        abort_unless($agent->isExternal(), 403);
        $isPrincipal = $agent->isPersonal() && $agent->principal_user_id === $user->id;
        abort_unless($user->isOwner() || $isPrincipal, 403);
    }
}
