<?php

namespace App\Services\Governance;

use App\Events\ApprovalDecided;
use App\Models\AgentAllowance;
use App\Models\Approval;
use App\Models\Run;
use App\Models\User;
use Closure;
use InvalidArgumentException;

/**
 * Routes decisions to the right human's "Needs you" inbox and executes them.
 *
 * Each feature registers a handler per approval kind (in a service provider):
 *   app(ApprovalService::class)->handle(Approval::KB_ACCESS, fn (Approval $a, string $decision, User $by) => ...);
 * The handler runs after the approval is marked decided.
 */
class ApprovalService
{
    /** @var array<string, Closure> */
    protected array $handlers = [];

    public function __construct(protected Notifier $notifier) {}

    public function handle(string $kind, Closure $handler): void
    {
        $this->handlers[$kind] = $handler;
    }

    /** The run's invoker, or the owner when there is none. */
    public static function approverFor(?Run $run): User
    {
        $invoker = $run?->invoker;
        if ($invoker && ! $invoker->isRemoved()) {
            return $invoker;
        }

        return User::owner() ?? throw new InvalidArgumentException('Workspace has no owner.');
    }

    /**
     * @param  array{kind: string, title: string, action_summary: string, reason?: string|null, approver?: User|null, run?: Run|null, agent_id?: int|null, thread_id?: int|null, channel_id?: int|null, requested_by_member_id?: int|null, context?: array|null, payload?: array|null, always_allow_key?: string|null}  $data
     */
    public function request(array $data): Approval
    {
        $run = $data['run'] ?? null;
        $approver = $data['approver'] ?? self::approverFor($run);

        // "Always allow this for this agent" short-circuits.
        $agentId = $data['agent_id'] ?? $run?->agent_id;
        if (! empty($data['always_allow_key']) && $agentId
            && AgentAllowance::where('agent_id', $agentId)->where('key', $data['always_allow_key'])->exists()) {
            $approval = Approval::create($this->attributes($data, $approver, $run, $agentId) + [
                'status' => Approval::APPROVED, 'decision' => 'always_allow', 'decided_at' => now(),
            ]);
            $this->runHandler($approval, 'approve', $approver);

            return $approval;
        }

        $approval = Approval::create($this->attributes($data, $approver, $run, $agentId));
        if ($run && $run->isActive() && in_array($approval->kind, [Approval::TOOL_CALL, Approval::EXTERNAL_REQUEST], true)) {
            $run->update(['status' => Run::WAITING_APPROVAL]);
            $run->agent->update(['status' => 'waiting']);
        }
        Audit::record('approval.requested', [
            'actor' => $approval->requestedBy, 'run' => $run, 'subject' => $approval,
            'inputs' => ['kind' => $approval->kind, 'title' => $approval->title],
        ]);
        $this->notifier->notify($approver);

        return $approval;
    }

    /**
     * @param  string  $decision  approve | deny | always_allow | post_anyway | grant | cancel
     */
    public function decide(Approval $approval, string $decision, User $by, array $extra = []): Approval
    {
        if (! $approval->isPending()) {
            return $approval;
        }
        $status = match ($decision) {
            'deny' => Approval::DENIED,
            'cancel' => Approval::CANCELLED,
            default => Approval::APPROVED,
        };
        $approval->update([
            'status' => $status,
            'decision' => $decision,
            'decided_by_user_id' => $by->id,
            'decided_at' => now(),
            'payload' => array_merge($approval->payload ?? [], $extra),
        ]);
        if ($decision === 'always_allow' && $approval->agent_id && $approval->always_allow_key) {
            AgentAllowance::firstOrCreate(
                ['agent_id' => $approval->agent_id, 'key' => $approval->always_allow_key],
                ['granted_by_user_id' => $by->id],
            );
        }
        Audit::record('approval.decided', [
            'actor' => $by, 'run' => $approval->run, 'subject' => $approval,
            'inputs' => ['decision' => $decision, 'kind' => $approval->kind],
        ]);
        $this->runHandler($approval, $decision, $by);
        ApprovalDecided::dispatch($approval);
        $this->notifier->notify($approval->approver);

        return $approval;
    }

    protected function runHandler(Approval $approval, string $decision, User $by): void
    {
        if ($handler = $this->handlers[$approval->kind] ?? null) {
            $handler($approval, $decision, $by);
        }
    }

    protected function attributes(array $data, User $approver, ?Run $run, ?int $agentId): array
    {
        return [
            'kind' => $data['kind'],
            'approver_user_id' => $approver->id,
            'requested_by_member_id' => $data['requested_by_member_id'] ?? $run?->agent?->member_id,
            'agent_id' => $agentId,
            'run_id' => $run?->id,
            'thread_id' => $data['thread_id'] ?? $run?->thread_id,
            'channel_id' => $data['channel_id'] ?? $run?->channel_id,
            'title' => $data['title'],
            'action_summary' => $data['action_summary'],
            'reason' => $data['reason'] ?? null,
            'context' => $data['context'] ?? ($run ? self::runContext($run) : null),
            'payload' => $data['payload'] ?? null,
            'always_allow_key' => $data['always_allow_key'] ?? null,
        ];
    }

    /** What the run has done so far, shown on the inbox card. */
    public static function runContext(Run $run): array
    {
        return [
            'run_id' => $run->id,
            'steps' => $run->steps()->latest('id')->limit(8)->get()->reverse()->values()
                ->map(fn ($s) => ['label' => $s->label, 'kind' => $s->kind, 'status' => $s->status])->all(),
            'actions_count' => $run->actions_count,
            'started_at' => $run->started_at?->toIso8601String(),
        ];
    }
}
