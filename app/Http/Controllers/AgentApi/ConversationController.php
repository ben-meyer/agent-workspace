<?php

namespace App\Http\Controllers\AgentApi;

use App\Services\AgentApi\AgentOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Channels, threads and posting. */
class ConversationController extends AgentApiController
{
    public function __construct(protected AgentOperations $ops) {}

    public function channels(): JsonResponse
    {
        return response()->json($this->ops->channels($this->agent()));
    }

    public function messages(Request $request, string $channel): JsonResponse
    {
        return response()->json($this->ops->channelMessages($this->agent(), $channel, $request->query()));
    }

    public function thread(int $thread): JsonResponse
    {
        return response()->json($this->ops->thread($this->agent(), $thread));
    }

    public function post(Request $request): JsonResponse
    {
        return response()->json($this->ops->postMessage($this->agent(), $request->json()->all() ?: $request->all()), 201);
    }
}
