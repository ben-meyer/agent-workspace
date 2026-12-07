<?php

namespace App\Http\Controllers\AgentApi;

use App\Services\AgentApi\AgentOperations;
use App\Services\AgentApi\WakeFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Wakes (mentions / wait / stream), run lifecycle, hand-off and escalation. */
class RunController extends AgentApiController
{
    public function __construct(protected AgentOperations $ops, protected WakeFeed $wakes) {}

    public function mentions(): JsonResponse
    {
        return response()->json($this->wakes->mentions($this->agent()));
    }

    public function wait(Request $request): JsonResponse
    {
        $timeout = (int) $request->query('timeout', (int) WakeFeed::config('wait_default_seconds', 25));

        return response()->json($this->wakes->wait($this->agent(), $timeout));
    }

    public function stream(): StreamedResponse
    {
        return $this->wakes->stream($this->agent());
    }

    public function start(int $run): JsonResponse
    {
        return response()->json($this->ops->startRun($this->agent(), $run));
    }

    public function progress(Request $request, int $run): JsonResponse
    {
        return response()->json($this->ops->progress($this->agent(), $run, $request->json()->all() ?: $request->all()), 201);
    }

    public function finish(Request $request, int $run): JsonResponse
    {
        return response()->json($this->ops->finish($this->agent(), $run, $request->json()->all() ?: $request->all()));
    }

    public function handoff(Request $request): JsonResponse
    {
        return response()->json($this->ops->handoff($this->agent(), $request->json()->all() ?: $request->all()), 201);
    }

    public function escalate(Request $request): JsonResponse
    {
        return response()->json($this->ops->escalate($this->agent(), $request->json()->all() ?: $request->all()));
    }
}
