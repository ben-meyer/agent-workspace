<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Read-only audit log, owner only. */
class AuditController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->isOwner(), 403);
        $filters = $request->validate([
            'agent' => ['nullable', 'integer'],
            'member' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $query = AuditLog::query()->with(['actor', 'invoker', 'agent.member'])->orderByDesc('id');
        if (! empty($filters['agent'])) {
            $query->where('agent_id', $filters['agent']);
        }
        if (! empty($filters['member'])) {
            $userId = User::where('member_id', $filters['member'])->value('id');
            $query->where(fn ($q) => $q->where('actor_member_id', $filters['member'])->when($userId, fn ($q2) => $q2->orWhere('invoker_user_id', $userId)));
        }
        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }
        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', $filters['from'].' 00:00:00');
        }
        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', $filters['to'].' 23:59:59');
        }

        $logs = $query->paginate(50)->withQueryString()->through(fn (AuditLog $l) => [
            'id' => $l->id,
            'created_at' => $l->created_at?->toIso8601String(),
            'actor' => $l->actor ? ['name' => $l->actor->name, 'kind' => $l->actor->kind] : null,
            'invoker' => $l->invoker?->name,
            'agent' => $l->agent?->member?->name,
            'action' => $l->action,
            'subject' => $l->subject_type ? class_basename($l->subject_type).' #'.$l->subject_id : null,
            'run_id' => $l->run_id,
            'inputs' => $l->inputs,
            'outputs' => $l->outputs,
            'cost_micros' => (int) $l->cost_micros,
        ]);

        return Inertia::render('audit/index', [
            'logs' => $logs,
            'filters' => $filters,
            'agents' => Agent::query()->with('member')->get()->map(fn ($a) => ['id' => $a->id, 'name' => $a->member->name])->sortBy('name')->values(),
            'members' => User::query()->with('member')->get()->filter(fn ($u) => $u->member)->map(fn ($u) => ['id' => $u->member_id, 'name' => $u->name])->sortBy('name')->values(),
            'actions' => AuditLog::query()->distinct()->orderBy('action')->pluck('action'),
        ]);
    }
}
