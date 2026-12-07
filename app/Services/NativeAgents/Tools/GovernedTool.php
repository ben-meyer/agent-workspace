<?php

namespace App\Services\NativeAgents\Tools;

use App\Models\AgentToolPolicy;
use App\Services\NativeAgents\ToolContext;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * Base for every tool a native agent gets. Enforces the policy inside the workspace:
 *  - deny: never offered (the catalog leaves it out)
 *  - ask: the SDK pauses the run before the tool executes and the workspace opens a "Needs you" approval
 *  - allow: runs; every call counts as a workspace action and is recorded as a run step
 */
abstract class GovernedTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct(protected ToolContext $ctx, protected string $policy = AgentToolPolicy::ALLOW) {}

    /** The name the model calls. */
    abstract public function name(): string;

    /** Key for "Always allow this for this agent" (tool:<server>/<tool>). */
    abstract public function allowanceKey(): string;

    /** Human wording used in approval titles: "wants to <label>". */
    abstract public function label(): string;

    abstract protected function execute(array $args): string;

    public function policy(): string
    {
        return $this->policy;
    }

    /** What exactly will happen with these arguments, rendered for the approver. */
    public function summarise(array $args): string
    {
        return $this->label().($args ? ":\n".$this->renderArgs($args) : '.');
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        $awaiting = $request->toolCallId() !== null && in_array($request->toolCallId(), $this->ctx->pausedCallIds, true);
        if ($this->policy !== AgentToolPolicy::ASK && ! $awaiting) {
            return false;
        }
        if (! $awaiting && $this->ctx->hasAllowance($this->allowanceKey())) {
            return false;
        }

        return Approval::required($this->reasonFrom($request));
    }

    public function handle(Request $request): Stringable|string
    {
        $args = $request->all();
        unset($args['approval_reason']);
        if (! $this->ctx->count($this->name())) {
            return 'The run was stopped (action limit reached); do not call more tools.';
        }
        try {
            $result = $this->execute($args);
            $this->ctx->step('Used '.$this->name(), ['tool' => $this->name(), 'args' => $this->redact($args)]);

            return $result;
        } catch (Throwable $e) {
            $this->ctx->step('Tool '.$this->name().' failed', ['tool' => $this->name(), 'error' => $e->getMessage()], 'failed');

            return 'Error: '.$e->getMessage();
        }
    }

    protected function reasonFrom(Request $request): ?string
    {
        $reason = trim((string) ($request->all()['approval_reason'] ?? ''));

        return $reason !== '' ? $reason : null;
    }

    /** Extra schema entry so the model can say why it needs an ask-policy tool. */
    protected function reasonField($schema): array
    {
        return $this->policy === AgentToolPolicy::ASK
            ? ['approval_reason' => $schema->string()->description('Why you need to do this. Shown to the human who approves it.')]
            : [];
    }

    protected function redact(array $args): array
    {
        return array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, 300) : $v, $args);
    }

    protected function renderArgs(array $args): string
    {
        $lines = [];
        foreach ($args as $key => $value) {
            if ($key === 'approval_reason') {
                continue;
            }
            $text = is_scalar($value) || $value === null
                ? (string) ($value === null ? 'null' : (is_bool($value) ? ($value ? 'yes' : 'no') : $value))
                : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = '- '.str_replace('_', ' ', (string) $key).': '.mb_substr($text, 0, 500);
        }

        return implode("\n", $lines);
    }
}
