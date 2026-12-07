<?php

namespace App\Services\AgentApi;

use App\Models\Agent;
use App\Models\Run;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Wakes for external agents: queued runs (mentions), long-poll (`wait`) and SSE (`stream`).
 * While an agent waits or streams it is marked reachable (agents.connected_until), and runs queued
 * while it was offline are delivered as soon as it connects.
 */
class WakeFeed
{
    public static function config(string $key, mixed $default = null): mixed
    {
        return config("workspace.agent_api.{$key}", $default);
    }

    /** Wake payload for a run. */
    public function payload(Run $run): array
    {
        $run->loadMissing(['channel', 'invoker', 'delegatedBy.member']);

        return [
            'run_id' => $run->id,
            'agent_id' => $run->agent_id,
            'channel' => $run->channel ? ['id' => $run->channel->id, 'name' => $run->channel->name] : null,
            'thread_id' => $run->thread_id,
            'trigger_message_id' => $run->trigger_message_id,
            'brief' => $run->brief,
            'invoker' => $run->invoker ? ['id' => $run->invoker->id, 'name' => $run->invoker->name] : null,
            'depth' => $run->depth,
            'delegated_by' => $run->delegatedBy?->member?->handle,
            'created_at' => $run->created_at?->toIso8601String(),
            'untrusted' => true,
        ];
    }

    /** Queued runs without blocking. @return array{runs: list<array>} */
    public function mentions(Agent $agent): array
    {
        $runs = Run::where('agent_id', $agent->id)->where('status', Run::QUEUED)->oldest('id')->get();

        return ['runs' => $runs->map(fn (Run $r) => $this->payload($r))->all()];
    }

    public function markReachable(Agent $agent, int $seconds): void
    {
        $until = now()->addSeconds($seconds);
        Agent::whereKey($agent->id)->update(['connected_until' => $until, 'last_seen_at' => now()]);
        $agent->connected_until = $until;
        $agent->last_seen_at = now();
        $agent->syncOriginal();
    }

    /** Queued runs not yet handed to the agent; marks them delivered. @return Collection<int, Run> */
    public function claim(Agent $agent): Collection
    {
        return DB::transaction(function () use ($agent) {
            $runs = Run::where('agent_id', $agent->id)->where('status', Run::QUEUED)->whereNull('delivered_at')
                ->oldest('id')->lockForUpdate()->get();
            if ($runs->isNotEmpty()) {
                Run::whereIn('id', $runs->modelKeys())->update(['delivered_at' => now()]);
            }

            return $runs;
        });
    }

    /**
     * Long-poll for wakes. Returns as soon as there is one, or empty after $timeout seconds.
     *
     * @return array{runs: list<array>}
     */
    public function wait(Agent $agent, int $timeout, ?int $max = null): array
    {
        $timeout = max(0, min($timeout, $max ?? (int) self::config('wait_max_seconds', 55)));
        $grace = (int) self::config('reachable_grace_seconds', 30);
        $this->markReachable($agent, $timeout + $grace);
        $deadline = microtime(true) + $timeout;
        $interval = max(5, (int) self::config('poll_interval_ms', 500)) * 1000;

        while (true) {
            $runs = $this->claim($agent);
            if ($runs->isNotEmpty()) {
                return ['runs' => $runs->map(fn (Run $r) => $this->payload($r))->all()];
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return ['runs' => []];
            }
            usleep((int) min($interval, $left * 1_000_000));
        }
    }

    /** Server-sent events: `event: wake` per run, heartbeat comments, ends after stream_max_seconds. */
    public function stream(Agent $agent): StreamedResponse
    {
        $max = (float) self::config('stream_max_seconds', 300);
        $heartbeat = (float) self::config('heartbeat_seconds', 15);
        $grace = (int) self::config('reachable_grace_seconds', 30);
        $interval = max(5, (int) self::config('poll_interval_ms', 500)) * 1000;

        return response()->stream(function () use ($agent, $max, $heartbeat, $grace, $interval) {
            $emit = function (string $chunk): void {
                echo $chunk;
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };
            $start = microtime(true);
            $lastBeat = $start;
            $lastMark = 0.0;
            $emit(": connected\n\n");

            while (microtime(true) - $start < $max) {
                if (microtime(true) - $lastMark >= min(10.0, $grace / 3)) {
                    $this->markReachable($agent, $grace + 15);
                    $lastMark = microtime(true);
                }
                foreach ($this->claim($agent) as $run) {
                    $emit("event: wake\nid: {$run->id}\ndata: ".json_encode($this->payload($run), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n");
                    $lastBeat = microtime(true);
                }
                if (microtime(true) - $lastBeat >= $heartbeat) {
                    $emit(": heartbeat\n\n");
                    $lastBeat = microtime(true);
                }
                if (connection_aborted()) {
                    break;
                }
                usleep($interval);
            }
            // Not reachable any more once the stream is gone (a reconnect marks it again).
            Agent::whereKey($agent->id)->update(['connected_until' => now()]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
