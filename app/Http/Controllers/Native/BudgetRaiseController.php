<?php

namespace App\Http\Controllers\Native;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\NativeAgents\BudgetRaiser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Owner or manager asks the owner (via the inbox) to raise an agent's monthly budget. */
class BudgetRaiseController extends Controller
{
    public function store(Request $request, Agent $agent, BudgetRaiser $raiser): RedirectResponse
    {
        $user = $request->user();
        $isManager = $agent->manager && $agent->manager->user?->id === $user->id;
        abort_unless($user->isOwner() || $isManager, 403, 'Only the owner or the agent\'s manager can request a budget raise.');
        $data = $request->validate([
            'monthly_run_limit' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'monthly_post_limit' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'monthly_cost_usd' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'per_run_action_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $limits = array_filter([
            'monthly_run_limit' => $data['monthly_run_limit'] ?? null,
            'monthly_post_limit' => $data['monthly_post_limit'] ?? null,
            'monthly_cost_limit_micros' => isset($data['monthly_cost_usd']) ? (int) round($data['monthly_cost_usd'] * 1_000_000) : null,
            'per_run_action_limit' => $data['per_run_action_limit'] ?? null,
        ], fn ($v) => $v !== null);
        $approval = $raiser->request($agent, $limits, $data['reason'] ?? null, null, $user);
        Inertia::flash('toast', ['type' => $approval ? 'success' : 'info', 'message' => $approval
            ? 'Budget raise sent to the owner\'s inbox.'
            : 'A budget raise is already waiting, or nothing was requested.']);

        return back();
    }
}
