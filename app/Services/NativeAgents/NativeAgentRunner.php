<?php

namespace App\Services\NativeAgents;

use App\Events\MessageDelta;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\Message;
use App\Models\Run;
use App\Services\Governance\ApprovalService;
use App\Services\Messaging\MessagePoster;
use App\Services\NativeAgents\Tools\GovernedTool;
use App\Services\Orchestration\RunManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message as AiMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\Error as StreamError;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use RuntimeException;
use Throwable;

/**
 * Runs one native agent with the Laravel AI SDK: builds the prompt from the thread, streams the reply
 * over Reverb, executes governed tools, stops for approvals, measures exact token cost and posts the reply.
 *
 * Approval flow (the SDK's own tool-approval mechanism):
 *  1. A tool whose policy is "ask" (and has no "always allow") reports Approval::required, so the SDK
 *     pauses the loop *before* executing it and the response carries the pending tool call.
 *  2. We pack the whole conversation so far (history, prompt, every step) into the approval payload,
 *     create a TOOL_CALL approval for the invoker and mark the run waiting_approval; the job ends.
 *  3. When the human decides, the TOOL_CALL handler dispatches ResumeNativeAgentRun, which calls resume():
 *     the stored conversation is rebuilt and the SDK is prompted with Decisions (approve executes the
 *     tool, reject tells the model it was denied) and continues the loop to the final reply.
 */
class NativeAgentRunner
{
    public function __construct(
        protected RunManager $runs,
        protected ConversationBuilder $conversation,
        protected ToolCatalog $catalog,
    ) {}

    public function run(Run $run): void
    {
        try {
            $agent = $run->agent;
            $ctx = new ToolContext($run, $agent, $this->runs);
            [$history, $prompt] = $this->conversation->conversation($run);
            $this->drive(
                $run, $ctx, $this->conversation->instructions($run),
                messages: $history, input: $prompt,
                stateBase: [...$history, new AiMessage('user', $prompt)],
            );
        } catch (Throwable $e) {
            $this->fail($run, $e);
        }
    }

    /**
     * Continue a run that stopped for approval.
     *
     * @param  list<array>  $state  MessageState::pack() of the paused conversation
     * @param  array<string, array{approved: bool, note?: string|null}>  $decisions  keyed by tool call id
     */
    public function resume(Run $run, array $state, array $decisions): void
    {
        try {
            $agent = $run->agent;
            $ctx = new ToolContext($run, $agent, $this->runs);
            $messages = MessageState::unpack($state);
            $available = collect($this->catalog->forRun($ctx))->map(fn (GovernedTool $t) => $t->name())->all();

            $map = [];
            $assistant = collect($messages)->whereInstanceOf(AssistantMessage::class)->last();
            foreach ($assistant?->toolCalls ?? [] as $call) {
                $d = $decisions[$call->id] ?? null;
                $map[$call->id] = ($d['approved'] ?? false) && in_array($call->name, $available, true)
                    ? Decision::approve()
                    : Decision::reject(($d['approved'] ?? false)
                        ? 'This tool is no longer available to you.'
                        : 'A human denied this tool call'.(! empty($d['note']) ? ': '.$d['note'] : '.').' Do not retry it; tell the person what you could not do.');
            }
            // Calls already answered before the pause have a result and are skipped by the SDK.
            $answered = collect($messages)->whereInstanceOf(ToolResultMessage::class)->flatMap(fn ($m) => $m->toolResults)->pluck('id')->all();
            $map = array_diff_key($map, array_flip($answered));
            if ($map === []) {
                throw new RuntimeException('Nothing to resume: no pending tool call.');
            }

            // Calls awaiting a decision stay gated on resume even if "always allow" was just granted,
            // otherwise the SDK would not treat the history as a pause.
            $ctx->pausedCallIds = array_keys($map);
            $this->drive(
                $run, $ctx, $this->conversation->instructions($run),
                messages: $messages, input: Decisions::from($map),
                stateBase: $messages, resuming: true,
            );
        } catch (Throwable $e) {
            $this->fail($run, $e);
        }
    }

    /**
     * @param  list<AiMessage>  $messages  the conversation handed to the agent
     * @param  list<AiMessage>  $stateBase  what to persist if the run pauses (before this call's own steps)
     */
    protected function drive(Run $run, ToolContext $ctx, string $instructions, array $messages, Decisions|string $input, array $stateBase, bool $resuming = false): void
    {
        $agent = $run->agent;
        $tools = $this->catalog->forRun($ctx);
        $sdkAgent = new AnonymousAgent($instructions, $messages, $tools);
        $provider = $agent->provider ?: config('ai.default');

        $stream = $sdkAgent->stream($input, [], $provider, $agent->model ?: null, 120);
        /** @var StreamedAgentResponse|null $final */
        $final = null;
        $stream->then(function ($response) use (&$final) {
            $final = $response;
        });

        $text = '';
        $buffer = '';
        $lastFlush = microtime(true);
        $seenStart = false;
        /** @var list<ToolResult> $early results of the calls approved on resume (arrive before the model's next step) */
        $early = [];
        foreach ($stream as $event) {
            if ($event instanceof StreamStart) {
                $seenStart = true;
            } elseif ($event instanceof ToolResultEvent && ! $seenStart && $resuming && ! $event->preliminary) {
                $early[] = $event->toolResult;
            } elseif ($event instanceof StreamError) {
                throw new RuntimeException($event->message);
            } elseif ($event instanceof TextDelta) {
                $text .= $event->delta;
                $buffer .= $event->delta;
                if (strlen($buffer) >= 80 || (microtime(true) - $lastFlush) > 0.2) {
                    $this->flush($run, $buffer);
                    $lastFlush = microtime(true);
                    if (! $this->stillActive($run)) {
                        $this->ended($run);

                        return;
                    }
                }
            }
        }
        $this->flush($run, $buffer);

        if (! $final) {
            throw new RuntimeException('The model returned no response.');
        }
        $this->account($run, $final);
        if (! $this->stillActive($run)) {
            $this->ended($run); // stopped by a human, or breached a limit while running

            return;
        }

        if ($final->pendingApprovals->isNotEmpty()) {
            $state = MessageState::withResults($stateBase, $early);
            $state = [...$state, ...MessageState::fromSteps($final->steps)];
            $this->pause($run, $ctx, $tools, $final, $state);

            return;
        }

        $reply = trim((string) ($final->steps->last()?->text ?: $final->text));
        $this->complete($run, $reply);
    }

    protected function complete(Run $run, string $reply): void
    {
        $run->refresh();
        $agent = $run->agent;
        if ($reply !== '' && $run->channel) {
            try {
                app(MessagePoster::class)->post($agent->member, $run->channel, $run->thread, $reply, ['run' => $run]);
            } catch (Throwable $e) {
                if ($run->refresh()->isActive()) {
                    $this->runs->finish($run, Run::FAILED, null, 'Could not post the reply: '.$e->getMessage());
                }

                return;
            }
        }
        if ($run->refresh()->isActive()) {
            $this->runs->finish($run, Run::COMPLETED, $reply !== '' ? Str::limit($reply, 200) : 'Finished without a reply.');
        }
    }

    /** The run ended while the model was still working (stopped, or a limit was breached). */
    protected function ended(Run $run): void
    {
        $this->maybeRequestBudgetRaise($run);
    }

    /** @param  list<GovernedTool>  $tools */
    protected function pause(Run $run, ToolContext $ctx, array $tools, StreamedAgentResponse $final, array $state): void
    {
        $byName = collect($tools)->keyBy(fn (GovernedTool $t) => $t->name());
        $pauseId = (string) Str::uuid();
        $packed = MessageState::pack($state);
        $first = true;
        $approvals = app(ApprovalService::class);
        $agentName = $run->agent->member->name;

        foreach ($final->pendingApprovals as $pending) {
            /** @var GovernedTool|null $tool */
            $tool = $byName[$pending->tool] ?? null;
            $args = $pending->arguments;
            $summary = $tool ? $tool->summarise($args) : "Call {$pending->tool}";
            $label = $tool ? $tool->label() : $pending->tool;
            $this->runs->step($run, 'approval', "Waiting for approval: {$label}", ['tool' => $pending->tool], 'waiting');
            $payload = [
                'pause_id' => $pauseId,
                'tool_call_id' => $pending->id,
                'tool' => $pending->tool,
                'tool_label' => $label,
                'args' => collect($args)->except('approval_reason')->all(),
            ];
            if ($first) {
                $payload['state'] = $packed;
                $first = false;
            }
            $approvals->request([
                'kind' => Approval::TOOL_CALL,
                'run' => $run,
                'title' => "{$agentName} wants to ".Str::lower(mb_substr($label, 0, 1)).mb_substr($label, 1),
                'action_summary' => $summary,
                'reason' => $pending->reason ?: ($run->brief ? 'You asked: '.Str::limit($run->brief, 240) : null),
                'always_allow_key' => $tool?->allowanceKey(),
                'payload' => $payload,
            ]);
        }
    }

    protected function account(Run $run, StreamedAgentResponse $final): void
    {
        $usage = $final->usage;
        if (($usage?->totalTokens() ?? 0) === 0) {
            $usage = MessageState::usageOf($final->steps);
        }
        $this->recordUsage($run, $usage);
    }

    protected function recordUsage(Run $run, TextUsage $usage): void
    {
        $agent = $run->agent;
        $provider = $agent->provider ?: config('ai.default');
        $model = $agent->model ?: config("ai.providers.{$provider}.models.text.default");
        $price = config("workspace_pricing.models.{$provider}.{$model}");
        // USD per million tokens equals micro-USD per token.
        $micros = $price ? (int) round($usage->inputTokens * ($price['input'] ?? 0) + $usage->outputTokens * ($price['output'] ?? 0)) : 0;
        if ($usage->totalTokens() > 0 || $micros > 0) {
            $this->runs->addCost($run, $usage->inputTokens, $usage->outputTokens, $micros);
        }
    }

    protected function flush(Run $run, string &$buffer): void
    {
        if ($buffer === '' || ! $run->channel_id) {
            $buffer = '';

            return;
        }
        try {
            MessageDelta::dispatch($run->channel_id, $run->id, $run->thread_id, $buffer);
        } catch (Throwable $e) {
            Log::debug('Delta broadcast failed: '.$e->getMessage());
        }
        $buffer = '';
    }

    protected function stillActive(Run $run): bool
    {
        return $run->refresh()->isActive();
    }

    protected function fail(Run $run, Throwable $e): void
    {
        Log::warning('Native run failed', ['run' => $run->id, 'error' => $e->getMessage()]);
        $run->refresh();
        if (! $run->isActive()) {
            return;
        }
        $this->runs->step($run, 'progress', 'Failed: '.Str::limit($e->getMessage(), 200), ['error' => Str::limit($e->getMessage(), 500)], 'failed');
        $this->runs->finish($run, Run::FAILED, null, Str::limit($e->getMessage(), 500));
        try {
            if ($run->channel) {
                app(MessagePoster::class)->post($run->agent->member, $run->channel, $run->thread,
                    "{$run->agent->member->name} couldn't finish this run. The error is in the run trace.",
                    ['kind' => Message::KIND_SYSTEM, 'run' => $run, 'count_action' => false, 'wake' => false, 'skip_hold' => true]);
            }
        } catch (Throwable) {
            // Quiet: a paused thread or budget must not hide the failure.
        }
    }

    /** A run stopped by its monthly budget asks the owner for a bigger one (once). */
    protected function maybeRequestBudgetRaise(Run $run): void
    {
        $agent = $run->agent->refresh();
        if (! str_contains((string) $run->error, 'budget')) {
            return;
        }
        app(BudgetRaiser::class)->request($agent, [
            'monthly_run_limit' => max($agent->monthly_run_limit * 2, $agent->monthly_run_limit + 50),
            'monthly_post_limit' => max($agent->monthly_post_limit * 2, $agent->monthly_post_limit + 100),
            'monthly_cost_limit_micros' => max($agent->monthly_cost_limit_micros * 2, $agent->monthly_cost_limit_micros + 5_000_000),
        ], 'The agent hit its monthly budget while working.', $run, null);
    }
}
