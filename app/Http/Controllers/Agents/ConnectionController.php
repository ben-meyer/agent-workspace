<?php

namespace App\Http\Controllers\Agents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agents\IssueTokenRequest;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AgentApi\TokenIssuer;
use App\Services\Agents\AgentHierarchy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

class ConnectionController extends Controller
{
    use FlashesToast;

    public function show(Request $request, Agent $agent): Response
    {
        $this->authorizeConnection($request->user(), $agent);
        $agent->loadMissing(['member', 'principal', 'manager']);
        $isOwner = $request->user()->isOwner();

        $tokens = $agent->tokens()->orderByDesc('created_at')->get()->map(fn (PersonalAccessToken $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'abilities' => $t->abilities ?? [],
            'client_limit' => $t->client_limit,
            'created_at' => $t->created_at?->toIso8601String(),
            'expires_at' => $t->expires_at?->toIso8601String(),
            'expired' => $t->expires_at?->isPast() ?? false,
            'last_used_at' => $t->last_used_at?->toIso8601String(),
            'last_used_ip' => $t->last_used_ip,
            'last_used_client' => $t->last_used_client,
        ]);

        $log = AuditLog::query()
            ->where(function ($q) use ($agent) {
                $q->where(fn ($w) => $w->where('agent_id', $agent->id)->where('action', 'like', 'agent_api.%'))
                    ->orWhere(fn ($w) => $w->where('action', 'like', 'agent.token.%')->where('inputs->agent_id', $agent->id));
            })
            ->latest('id')->limit(15)->get()
            ->map(fn (AuditLog $l) => [
                'id' => $l->id,
                'action' => $l->action,
                'ip' => $l->ip,
                'at' => $l->created_at?->toIso8601String(),
                'detail' => collect($l->outputs ?? $l->inputs ?? [])->only(['name', 'client', 'tool', 'abilities'])->map(fn ($v) => is_array($v) ? implode(', ', $v) : (string) $v)->implode(' · ') ?: null,
            ]);

        $lastMention = $agent->runs()->with('channel:id,name')->latest('id')->first();

        return Inertia::render('agents/connection', [
            'agent' => [
                'id' => $agent->id,
                'member' => $agent->member->toCard(),
                'scope' => $agent->scope,
                'role' => $agent->role,
                'status' => $agent->status,
                'reachability' => $agent->reachability(),
                'last_seen_at' => $agent->last_seen_at?->toIso8601String(),
                'connected_until' => $agent->connected_until?->toIso8601String(),
                'client_label' => $agent->client_label,
                'manager_name' => $agent->manager?->name,
                'principal_name' => $agent->principal?->name,
                'scopes' => $agent->scopes ?? [],
                'asks_for_approval' => $agent->asks_for_approval,
                'declared_tools' => $agent->declared_tools ?? [],
                'wake_policy' => $agent->wake_policy,
                'wake_member_ids' => $agent->wakePermissions()->pluck('member_id')->map(fn ($i) => (int) $i)->all(),
                'last_run' => $lastMention ? [
                    'at' => ($lastMention->started_at ?? $lastMention->created_at)?->toIso8601String(),
                    'channel_name' => $lastMention->channel?->name,
                ] : null,
            ],
            'tokens' => $tokens,
            'log' => $log,
            'issued' => $request->session()->get('issued_token'),
            'app_url' => rtrim((string) config('app.url'), '/'),
            'people' => AgentHierarchy::humanOptions(),
            'can' => ['edit_wake' => true, 'owner' => $isOwner],
            'default_expiry_days' => 30,
        ]);
    }

    public function issue(IssueTokenRequest $request, Agent $agent, TokenIssuer $issuer): RedirectResponse
    {
        $this->authorizeConnection($request->user(), $agent);
        $data = $request->validated();
        $abilities = array_values(array_intersect($data['abilities'], $agent->scopes ?? []));

        $result = $issuer->issue(
            $agent,
            $data['name'],
            $abilities,
            now()->addDays((int) $data['expires_in_days']),
            $data['client_limit'] ?? null,
        );

        return back()->with('issued_token', $this->flash($result, 'issued'));
    }

    public function rotate(Request $request, Agent $agent, int $token, TokenIssuer $issuer): RedirectResponse
    {
        $this->authorizeConnection($request->user(), $agent);
        $old = $agent->tokens()->findOrFail($token);
        $result = $issuer->rotate($old);

        return back()->with('issued_token', $this->flash($result, 'rotated'));
    }

    public function revoke(Request $request, Agent $agent, int $token, TokenIssuer $issuer): RedirectResponse
    {
        $this->authorizeConnection($request->user(), $agent);
        $issuer->revoke($agent->tokens()->findOrFail($token));

        $this->toast('Token revoked. Anything using it is signed out now.');

        return back();
    }

    /** Owner for workspace agents, the principal for personal ones. Native agents have no connection. */
    protected function authorizeConnection(User $user, Agent $agent): void
    {
        abort_unless($agent->isExternal(), 404);
        $allowed = $agent->isPersonal() ? $agent->principal_user_id === $user->id : $user->isOwner();
        abort_unless($allowed, 403);
    }

    /** The plain token is flashed to the session exactly once and never stored. */
    protected function flash(array $result, string $kind): array
    {
        /** @var PersonalAccessToken $model */
        $model = $result['model'];

        return [
            'kind' => $kind,
            'token' => $result['token'],
            'name' => $model->name,
            'abilities' => $model->abilities,
            'expires_at' => $model->expires_at?->toIso8601String(),
            'client_limit' => $model->client_limit,
        ];
    }
}
