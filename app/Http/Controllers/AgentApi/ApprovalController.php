<?php

namespace App\Http\Controllers\AgentApi;

use App\Services\AgentApi\ApprovalOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Voluntary approvals and agent proposals. */
class ApprovalController extends AgentApiController
{
    public function __construct(protected ApprovalOperations $approvals) {}

    public function request(Request $request): JsonResponse
    {
        return response()->json($this->approvals->request($this->agent(), $request->json()->all() ?: $request->all()), 201);
    }

    public function show(int $approval): JsonResponse
    {
        return response()->json($this->approvals->check($this->agent(), $approval));
    }

    public function propose(Request $request): JsonResponse
    {
        return response()->json($this->approvals->propose($this->agent(), $request->json()->all() ?: $request->all()), 201);
    }

    public function proposal(int $approval): JsonResponse
    {
        return response()->json($this->approvals->proposalStatus($this->agent(), $approval));
    }
}
