<?php

namespace App\Http\Controllers\AgentApi;

use App\Services\AgentApi\AgentOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /me, POST /usage, PUT /tools */
class SessionController extends AgentApiController
{
    public function __construct(protected AgentOperations $ops) {}

    public function me(): JsonResponse
    {
        return response()->json($this->ops->me($this->ctx()));
    }

    public function usage(Request $request): JsonResponse
    {
        return response()->json($this->ops->usage($this->agent(), $request->json()->all() ?: $request->all()));
    }

    public function tools(Request $request): JsonResponse
    {
        return response()->json($this->ops->declareTools($this->agent(), $request->json()->all() ?: $request->all()));
    }
}
