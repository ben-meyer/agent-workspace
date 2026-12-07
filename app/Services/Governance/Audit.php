<?php

namespace App\Services\Governance;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Run;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit trail for every run, post, tool call, approval, grant and config change.
 */
class Audit
{
    /**
     * @param  array{actor?: Member|User|Agent|null, invoker?: User|int|null, run?: Run|null, subject?: Model|null, inputs?: array|null, outputs?: array|null, cost_micros?: int}  $context
     */
    public static function record(string $action, array $context = []): AuditLog
    {
        $actor = $context['actor'] ?? auth()->user();
        $actorMemberId = match (true) {
            $actor instanceof Member => $actor->id,
            $actor instanceof User => $actor->member_id,
            $actor instanceof Agent => $actor->member_id,
            default => null,
        };
        $agentId = $actor instanceof Agent ? $actor->id
            : ($actor instanceof Member && $actor->isAgent() ? $actor->agent?->id : null);
        $run = $context['run'] ?? null;
        $invoker = $context['invoker'] ?? $run?->invoker_user_id;
        $subject = $context['subject'] ?? null;

        return AuditLog::create([
            'actor_member_id' => $actorMemberId,
            'invoker_user_id' => $invoker instanceof User ? $invoker->id : $invoker,
            'agent_id' => $agentId ?? $run?->agent_id,
            'run_id' => $run?->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'inputs' => $context['inputs'] ?? null,
            'outputs' => $context['outputs'] ?? null,
            'cost_micros' => $context['cost_micros'] ?? 0,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }
}
