<?php

namespace App\Services\NativeAgents;

use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * (De)serialises an SDK conversation so a run that stops for a tool approval can be resumed later,
 * possibly by another worker. The paused state is the history, the prompt and every step taken so far.
 */
class MessageState
{
    /** @param  list<Message>  $messages */
    public static function pack(array $messages): array
    {
        return array_map(function (Message $m) {
            return match (true) {
                $m instanceof AssistantMessage => [
                    'role' => 'assistant',
                    'content' => $m->content,
                    'tool_calls' => $m->toolCalls->map(fn (ToolCall $c) => $c->toArray())->values()->all(),
                    'replay_blocks' => $m->replayBlocks,
                    'replay_provider' => $m->replayBlocksProvider,
                ],
                $m instanceof ToolResultMessage => [
                    'role' => 'tool_result',
                    'tool_results' => $m->toolResults->map(fn (ToolResult $r) => $r->toArray())->values()->all(),
                ],
                default => ['role' => $m->role->value, 'content' => $m->content],
            };
        }, $messages);
    }

    /** @return list<Message> */
    public static function unpack(array $data): array
    {
        return array_map(function (array $m) {
            return match ($m['role']) {
                'assistant' => new AssistantMessage(
                    (string) ($m['content'] ?? ''),
                    collect($m['tool_calls'] ?? [])->map(fn ($c) => ToolCall::fromArray($c)),
                    $m['replay_blocks'] ?? [],
                    $m['replay_provider'] ?? null,
                ),
                'tool_result' => new ToolResultMessage(collect($m['tool_results'] ?? [])->map(fn ($r) => ToolResult::fromArray($r))),
                default => new Message($m['role'], $m['content'] ?? ''),
            };
        }, $data);
    }

    /**
     * The assistant / tool-result messages a (possibly paused) run produced, from its steps.
     *
     * @param  Collection<int, Step>  $steps
     * @return list<Message>
     */
    public static function fromSteps(Collection $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $out[] = new AssistantMessage($step->text, collect($step->toolCalls), $step->replayBlocks);
            if (! empty($step->toolResults)) {
                $out[] = new ToolResultMessage(collect($step->toolResults));
            }
        }

        return $out;
    }

    /**
     * Add the results of tool calls that were approved (or denied) to a paused history, merging
     * into the pause turn's own partial results the way the SDK does, in the order of the calls.
     *
     * @param  list<Message>  $messages
     * @param  list<ToolResult>  $results
     * @return list<Message>
     */
    public static function withResults(array $messages, array $results): array
    {
        if ($results === []) {
            return $messages;
        }
        $last = end($messages);
        if ($last instanceof ToolResultMessage) {
            array_pop($messages);
            $results = [...$last->toolResults->all(), ...$results];
        }
        $assistant = collect($messages)->whereInstanceOf(AssistantMessage::class)->last();
        $positions = $assistant ? $assistant->toolCalls->pluck('id')->flip() : collect();
        $ordered = collect($results)->sortBy(fn (ToolResult $r) => $positions[$r->id] ?? PHP_INT_MAX)->values();
        $messages[] = new ToolResultMessage($ordered);

        return $messages;
    }

    /** @param  Collection<int, Step>  $steps */
    public static function usageOf(Collection $steps): TextUsage
    {
        return $steps->reduce(fn (TextUsage $carry, Step $s) => $carry->add($s->usage), new TextUsage);
    }
}
