<?php

namespace App\Providers;

use App\Services\AgentApi\AgentOperations;
use App\Services\AgentApi\ApprovalOperations;
use App\Services\AgentApi\KnowledgeOperations;
use App\Services\AgentApi\TokenIssuer;
use App\Services\AgentApi\WakeFeed;
use App\Services\Governance\ApprovalService;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings, approval handlers and hooks owned by the Agents slice.
 */
class AgentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerApi();
    }

    public function boot(): void
    {
        $this->bootApi();
    }

    // ---- Agent API + MCP server -------------------------------------------------

    protected function registerApi(): void
    {
        foreach ([AgentOperations::class, KnowledgeOperations::class, ApprovalOperations::class, WakeFeed::class, TokenIssuer::class] as $service) {
            $this->app->singleton($service);
        }
    }

    protected function bootApi(): void
    {
        // Approval handlers: personal-agent drafts, voluntary requests, proposed agents.
        $this->app->make(ApprovalOperations::class)->registerHandlers($this->app->make(ApprovalService::class));
    }
}
