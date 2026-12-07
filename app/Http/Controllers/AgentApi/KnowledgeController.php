<?php

namespace App\Http\Controllers\AgentApi;

use App\Services\AgentApi\KnowledgeOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Knowledge bases and skills (delegated to KnowledgeService / SkillLibrary). */
class KnowledgeController extends AgentApiController
{
    public function __construct(protected KnowledgeOperations $kb) {}

    public function index(): JsonResponse
    {
        return response()->json($this->kb->list($this->agent()));
    }

    public function search(Request $request): JsonResponse
    {
        return response()->json($this->kb->search($this->agent(), $request->query()));
    }

    public function show(Request $request, string $kb, int $item): JsonResponse
    {
        return response()->json($this->kb->readItem($this->agent(), $kb, $item, $request->query()));
    }

    public function store(Request $request, string $kb): JsonResponse
    {
        return response()->json($this->kb->writeItem($this->agent(), $kb, null, $request->json()->all() ?: $request->all()), 201);
    }

    public function update(Request $request, string $kb, int $item): JsonResponse
    {
        return response()->json($this->kb->writeItem($this->agent(), $kb, $item, $request->json()->all() ?: $request->all()));
    }

    public function requestAccess(Request $request, string $kb): JsonResponse
    {
        return response()->json($this->kb->requestAccess($this->agent(), $kb, $request->json()->all() ?: $request->all()), 201);
    }

    public function skills(): JsonResponse
    {
        return response()->json($this->kb->skills($this->agent()));
    }

    public function skill(string $slug): JsonResponse
    {
        return response()->json($this->kb->skill($this->agent(), $slug));
    }
}
