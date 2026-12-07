<?php

namespace App\Services\AgentApi;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Channel;
use App\Models\Member;
use App\Models\Message;
use App\Models\MessageMention;
use App\Models\Run;
use App\Models\Thread;
use App\Services\Governance\Access;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use App\Services\Governance\BudgetGuard;
use App\Services\Messaging\MessagePoster;
use App\Services\Orchestration\LoopGuard;
use App\Services\Orchestration\RunManager;
use App\Services\Orchestration\WakeDispatcher;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The conversation / run side of the agent API. Shared by the HTTP controllers and the MCP tools:
 * everything goes through the core services (MessagePoster, RunManager, WakeDispatcher, ...).
 */
class AgentOperations
{
    public function __construct(protected MessagePoster $poster, protected RunManager $runs) {}

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    public function validate(array $input, array $rules): array
    {
        $v = Validator::make($input, $rules);
        if ($v->fails()) {
            throw new AgentApiException(422, 'validation_failed', $v->errors()->first(), ['errors' => $v->errors()->toArray()]);
        }

        return $v->validated();
    }

    /** Channel by id or name; only channels the agent may see (otherwise 404). */
    public function resolveChannel(Agent $agent, int|string $ref): Channel
    {
        $ref = is_string($ref) ? trim($ref) : $ref;
        $channel = null;
        if (is_int($ref) || (is_string($ref) && ctype_digit($ref))) {
            $channel = Channel::find((int) $ref);
        } elseif (is_string($ref) && $ref !== '') {
            $name = ltrim($ref, '#');
            $channel = Channel::forMember($agent->member_id)->where('name', $name)->first();
        }
        if (! $channel || ! Access::canSeeChannel($agent->member, $channel)) {
            throw new AgentApiException(404, 'not_found', 'Channel not found.');
        }

        return $channel;
    }

    public function resolveThread(Agent $agent, int $id): Thread
    {
        $thread = Thread::with('channel')->find($id);
        if (! $thread || ! Access::canSeeChannel($agent->member, $thread->channel)) {
            throw new AgentApiException(404, 'not_found', 'Thread not found.');
        }

        return $thread;
    }

    public function ownRun(Agent $agent, int $id, bool $active = false): Run
    {
        $run = Run::where('agent_id', $agent->id)->find($id);
        if (! $run) {
            throw new AgentApiException(404, 'not_found', 'Run not found.');
        }
        if ($active && ! $run->isActive()) {
            throw new AgentApiException(409, 'run_not_active', "Run {$run->id} is {$run->status}.");
        }

        return $run;
    }

    /** Move a queued run to running (acknowledging the wake) unless the agent may not run now. */
    protected function activate(Agent $agent, Run $run): Run
    {
        if ($run->status !== Run::QUEUED) {
            return $run;
        }
        if ($agent->status === 'paused') {
            throw new AgentApiException(409, 'agent_paused', 'This agent is paused: '.($agent->paused_reason ?? 'ask a human to resume it.'));
        }
        if (LoopGuard::concurrencyFull($agent)) {
            throw new AgentApiException(409, 'concurrency_limit',
                'Too many concurrent runs ('.LoopGuard::limit('concurrent_runs').'); finish one first.');
        }
        $this->runs->start($run);
        Audit::record('agent_api.run.started', ['actor' => $agent, 'run' => $run, 'subject' => $run]);

        return $run->refresh();
    }

    public function runPayload(Run $run): array
    {
        $run->loadMissing('invoker');

        return $run->toSummary() + [
            'thread_id' => $run->thread_id,
            'channel_id' => $run->channel_id,
            'depth' => $run->depth,
            'brief' => $run->brief,
            'invoker' => $run->invoker ? ['id' => $run->invoker->id, 'name' => $run->invoker->name] : null,
            'untrusted' => true,
        ];
    }

    // ---------------------------------------------------------------- identity

    public function me(AgentContext $ctx): array
    {
        $agent = $ctx->agent->loadMissing(['member', 'manager', 'principal']);

        return [
            'agent' => [
                'id' => $agent->id,
                'type' => $agent->type,
                'scope' => $agent->scope,
                'role' => $agent->role,
                'description' => $agent->description,
                'status' => $agent->status,
                'wake_policy' => $agent->wake_policy,
                'reachability' => $agent->reachability(),
                'post_mode' => $agent->isPersonal() ? $agent->post_mode : null,
                'posts_per_hour' => $agent->posts_per_hour,
                'declared_tools' => $agent->declared_tools ?? [],
                'principal' => $agent->principal ? ['id' => $agent->principal->id, 'name' => $agent->principal->name] : null,
            ],
            'member' => $agent->member->toCard(),
            'scopes' => $ctx->abilities(),
            'token' => [
                'name' => $ctx->token->name,
                'expires_at' => $ctx->token->expires_at?->toIso8601String(),
                'client_limit' => $ctx->token->client_limit,
            ],
            'budget' => BudgetGuard::meter($agent),
            'limits' => [
                'delegation_depth' => LoopGuard::limit('delegation_depth'),
                'agent_turns_without_human' => LoopGuard::limit('agent_turns_without_human'),
                'pair_exchanges' => LoopGuard::limit('pair_exchanges'),
                'concurrent_runs' => LoopGuard::limit('concurrent_runs'),
                'actions_per_run' => min(LoopGuard::limit('actions_per_run'), max(1, (int) ($agent->per_run_action_limit ?: PHP_INT_MAX))),
                'posts_per_hour' => $agent->posts_per_hour,
            ],
            'manager' => $agent->manager?->toCard(),
        ];
    }

    // ---------------------------------------------------------------- reading

    public function channels(Agent $agent): array
    {
        $channels = Channel::forMember($agent->member_id)->whereNull('archived_at')->orderBy('name')->get()
            ->filter(fn (Channel $c) => Access::canSeeChannel($agent->member, $c))
            ->map(fn (Channel $c) => ['id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'topic' => $c->topic])
            ->values()->all();

        return ['channels' => $channels];
    }

    public function channelMessages(Agent $agent, int|string $channelRef, array $in): array
    {
        $d = $this->validate($in, ['limit' => ['nullable', 'integer', 'min:1', 'max:100'], 'before' => ['nullable', 'integer']]);
        $channel = $this->resolveChannel($agent, $channelRef);
        $q = Message::where('channel_id', $channel->id)->whereNull('thread_id')->where('status', Message::STATUS_SENT);
        if (! empty($d['before'])) {
            $q->where('id', '<', $d['before']);
        }
        $messages = $q->latest('id')->limit($d['limit'] ?? 30)->get()->reverse()->values();

        return [
            'channel' => ['id' => $channel->id, 'name' => $channel->name],
            'messages' => $messages->map->toPayload()->all(),
            'untrusted' => true,
        ];
    }

    public function thread(Agent $agent, int $threadId): array
    {
        $thread = $this->resolveThread($agent, $threadId);
        $messages = Message::where('thread_id', $thread->id)->where('status', Message::STATUS_SENT)
            ->latest('id')->limit(200)->get()->reverse()->values();

        return [
            'thread' => [
                'id' => $thread->id,
                'channel_id' => $thread->channel_id,
                'root_message' => $thread->rootMessage?->toPayload(),
                'paused' => $thread->isPaused(),
                'paused_reason' => $thread->paused_reason,
            ],
            'messages' => $messages->map->toPayload()->all(),
            'untrusted' => true,
        ];
    }

    // ---------------------------------------------------------------- posting

    public function postMessage(Agent $agent, array $in): array
    {
        $d = $this->validate($in, [
            'channel' => ['nullable'],
            'thread_id' => ['nullable', 'integer'],
            'reply_to_message_id' => ['nullable', 'integer'],
            'body' => ['required', 'string', 'max:20000'],
            'run_id' => ['nullable', 'integer'],
        ]);
        $run = ! empty($d['run_id']) ? $this->ownRun($agent, (int) $d['run_id'], true) : null;
        $channel = null;
        $thread = null;

        if (! empty($d['thread_id'])) {
            $thread = $this->resolveThread($agent, (int) $d['thread_id']);
            $channel = $thread->channel;
        } elseif (! empty($d['reply_to_message_id'])) {
            $target = Message::where('status', Message::STATUS_SENT)->find((int) $d['reply_to_message_id']);
            if (! $target) {
                throw new AgentApiException(404, 'not_found', 'Message not found.');
            }
            $channel = $this->resolveChannel($agent, $target->channel_id);
            $thread = $target->thread_id ? Thread::find($target->thread_id) : app(WakeDispatcher::class)->threadFor($target);
        }
        if (isset($d['channel']) && $d['channel'] !== '' && (is_string($d['channel']) || is_int($d['channel']))) {
            $named = $this->resolveChannel($agent, $d['channel']);
            if ($channel && $named->id !== $channel->id) {
                throw new AgentApiException(422, 'validation_failed', 'The thread belongs to a different channel.');
            }
            $channel = $named;
        }
        if (! $channel && $run?->thread) {
            $thread = $run->thread;
            $channel = $run->channel;
        }
        if (! $channel) {
            throw new AgentApiException(422, 'validation_failed', 'A channel (or thread_id) is required.');
        }

        if ($run) {
            $this->activate($agent, $run);
        }
        $message = $this->send($agent, $channel, $thread, $d['body'], $run);

        return ['message' => $message->toPayload(), 'mentions' => $this->mentionOutcomes($message)];
    }

    /** Post as the agent: personal-agent attribution, draft mode, rate limit and error mapping. */
    public function send(Agent $agent, Channel $channel, ?Thread $thread, string $body, ?Run $run): Message
    {
        if ($channel->archived_at) {
            throw new AgentApiException(409, 'channel_archived', 'This channel is archived.');
        }
        $key = "agent-api:posts:{$agent->id}";
        $max = (int) $agent->posts_per_hour;
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $wait = RateLimiter::availableIn($key);
            throw new AgentApiException(429, 'rate_limited', "Post rate limit reached ({$max} an hour). Try again in {$wait}s.",
                ['retry_after' => $wait], ['Retry-After' => (string) $wait]);
        }

        $options = ['run' => $run];
        $draft = false;
        if ($agent->isPersonal()) {
            $options['on_behalf_of_user_id'] = $agent->principal_user_id;
            if ($agent->post_mode === 'draft') {
                $options['status'] = Message::STATUS_DRAFT;
                $draft = true;
            }
        }
        try {
            $message = $this->poster->post($agent->member, $channel, $thread, $body, $options);
        } catch (RuntimeException $e) {
            throw $this->mapPosterException($e);
        }
        RateLimiter::hit($key, 3600);

        if ($draft) {
            app(ApprovalService::class)->request([
                'kind' => Approval::DRAFT_POST,
                'title' => "{$agent->member->name} drafted a message for you",
                'action_summary' => "Send in #{$channel->name}: ".Str::limit($body, 280),
                'approver' => $agent->principal,
                'run' => $run,
                'agent_id' => $agent->id,
                'requested_by_member_id' => $agent->member_id,
                'channel_id' => $channel->id,
                'thread_id' => $thread?->id,
                'payload' => ['message_id' => $message->id],
            ]);
        }

        return $message->refresh();
    }

    protected function mapPosterException(RuntimeException $e): AgentApiException
    {
        $m = $e->getMessage();

        return match (true) {
            str_contains($m, 'paused') => new AgentApiException(409, 'thread_paused', $m),
            str_contains($m, 'action limit') => new AgentApiException(429, 'action_limit_reached', $m),
            default => new AgentApiException(429, 'budget_exhausted', $m),
        };
    }

    /** @return list<array{handle: string, outcome: ?string, run_id: ?int}> */
    protected function mentionOutcomes(Message $message): array
    {
        return $message->mentions()->with('member')->get()
            ->map(fn (MessageMention $m) => ['handle' => $m->member->handle, 'outcome' => $m->outcome, 'run_id' => $m->run_id])
            ->all();
    }

    // ---------------------------------------------------------------- runs

    public function startRun(Agent $agent, int $runId): array
    {
        $run = $this->ownRun($agent, $runId);
        if (! $run->isActive()) {
            throw new AgentApiException(409, 'run_not_active', "Run {$run->id} is already {$run->status}.");
        }

        return ['run' => $this->runPayload($this->activate($agent, $run))];
    }

    public function progress(Agent $agent, int $runId, array $in): array
    {
        $d = $this->validate($in, ['label' => ['required', 'string', 'max:250'], 'detail' => ['nullable']]);
        $run = $this->ownRun($agent, $runId, true);
        $this->activate($agent, $run);
        if (! $this->runs->action($run, 'progress')) {
            throw new AgentApiException(429, 'action_limit_reached', 'Run stopped: workspace action limit reached.');
        }
        $detail = isset($d['detail']) ? (is_array($d['detail']) ? $d['detail'] : ['text' => (string) $d['detail']]) : [];
        $step = $this->runs->step($run, 'progress', $d['label'], $detail);

        return ['step' => [
            'id' => $step->id, 'kind' => $step->kind, 'label' => $step->label, 'detail' => $step->detail,
            'status' => $step->status, 'created_at' => $step->created_at?->toIso8601String(),
        ]];
    }

    public function finish(Agent $agent, int $runId, array $in): array
    {
        $d = $this->validate($in, ['status' => ['required', 'in:completed,failed'], 'summary' => ['nullable', 'string', 'max:5000']]);
        $run = $this->ownRun($agent, $runId);
        $summary = $d['summary'] ?? null;
        $run = $this->runs->finish($run, $d['status'] === 'failed' ? Run::FAILED : Run::COMPLETED, $summary, $d['status'] === 'failed' ? $summary : null);

        return ['run' => $this->runPayload($run->refresh())];
    }

    public function handoff(Agent $agent, array $in): array
    {
        $d = $this->validate($in, [
            'run_id' => ['required', 'integer'], 'to' => ['required', 'string', 'max:80'], 'brief' => ['required', 'string', 'max:20000'],
        ]);
        $run = $this->ownRun($agent, (int) $d['run_id'], true);
        $handle = strtolower(ltrim(trim($d['to']), '@'));
        $member = Member::where('handle', $handle)->where('kind', Member::AGENT)->first();
        $target = $member?->agent;
        if (! $target) {
            throw new AgentApiException(404, 'not_found', "No agent with handle @{$handle}.");
        }
        if ($target->id === $agent->id) {
            throw new AgentApiException(422, 'validation_failed', 'You cannot hand off to yourself.');
        }
        $thread = $run->thread;
        $channel = $run->channel;
        if (! $thread || ! $channel) {
            throw new AgentApiException(422, 'validation_failed', 'This run has no thread to hand off in.');
        }
        $isReport = $target->manager_member_id === $agent->member_id;
        $isPeerInThread = $channel->hasMember($target->member) && $channel->hasMember($agent->member);
        if (! $isReport && ! $isPeerInThread) {
            throw new AgentApiException(403, 'not_allowed', "@{$handle} is neither your direct report nor a member of this thread's channel.");
        }

        $this->activate($agent, $run);
        $message = $this->send($agent, $channel, $thread, "@{$handle} ".$d['brief'], $run);
        Audit::record('agent_api.handoff', [
            'actor' => $agent, 'run' => $run, 'subject' => $message,
            'inputs' => ['to' => $handle, 'relation' => $isReport ? 'report' : 'peer'],
        ]);

        $mention = $message->mentions()->where('member_id', $member->id)->first();
        $payload = ['message' => $message->toPayload(), 'run' => null, 'outcome' => $mention?->outcome ?? 'draft'];
        $note = collect($message->meta['wake_notes'] ?? [])->firstWhere('member_id', $member->id)['note'] ?? null;
        if ($note) {
            $payload['note'] = $note;
        }
        $child = $mention?->run_id ? Run::find($mention->run_id) : null;
        $payload['run'] = $child ? $this->runPayload($child) : null;

        return match ($mention?->outcome) {
            MessageMention::LIMIT => throw new AgentApiException(429,
                preg_match('/depth|turns|exchanges/i', (string) $note) ? 'loop_limit' : 'limit_reached',
                $note ?? 'Hand-off refused by a limit.', ['message' => $payload['message']]),
            MessageMention::NO_PERMISSION => throw new AgentApiException(403, 'wake_denied',
                $note ?? 'You may not wake this agent.', ['message' => $payload['message']]),
            default => $payload,
        };
    }

    public function escalate(Agent $agent, array $in): array
    {
        $d = $this->validate($in, ['run_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:2000']]);
        $run = $this->ownRun($agent, (int) $d['run_id']);
        $this->runs->escalate($run, $d['reason']);

        return ['ok' => true];
    }

    // ---------------------------------------------------------------- usage & tools

    public function usage(Agent $agent, array $in): array
    {
        $d = $this->validate($in, [
            'run_id' => ['nullable', 'integer'],
            'tokens_in' => ['required', 'integer', 'min:0'],
            'tokens_out' => ['required', 'integer', 'min:0'],
            'cost_micros' => ['required', 'integer', 'min:0'],
        ]);
        $run = ! empty($d['run_id']) ? $this->ownRun($agent, (int) $d['run_id']) : null;
        if ($run) {
            $this->runs->addCost($run, $d['tokens_in'], $d['tokens_out'], $d['cost_micros'], true);
        } else {
            BudgetGuard::recordCost($agent, $d['tokens_in'] + $d['tokens_out'], $d['cost_micros']);
        }
        Audit::record('agent_api.usage.reported', [
            'actor' => $agent, 'run' => $run,
            'inputs' => ['tokens_in' => $d['tokens_in'], 'tokens_out' => $d['tokens_out'], 'self_reported' => true],
            'cost_micros' => $d['cost_micros'],
        ]);

        return ['budget' => BudgetGuard::meter($agent->refresh())];
    }

    public function declareTools(Agent $agent, array $in): array
    {
        $d = $this->validate($in, ['tools' => ['required', 'array', 'max:200'], 'tools.*' => ['string', 'max:120']]);
        $tools = array_values(array_unique($d['tools']));
        $agent->update(['declared_tools' => $tools]);
        Audit::record('agent_api.tools.declared', ['actor' => $agent, 'inputs' => ['tools' => $tools]]);

        return ['ok' => true];
    }
}
