<?php

namespace App\Http\Controllers\AgentApi;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\AgentApi\AgentContext;

/** Base for the agent API controllers: the authenticated agent comes from the token middleware. */
abstract class AgentApiController extends Controller
{
    protected function ctx(): AgentContext
    {
        return AgentContext::current();
    }

    protected function agent(): Agent
    {
        return $this->ctx()->agent;
    }
}
