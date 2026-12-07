<?php

namespace App\Http\Middleware\AgentApi;

use App\Services\AgentApi\AgentApiException;
use App\Services\AgentApi\AgentContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware: `RequireAbility::class.':read'`. */
class RequireAbility
{
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $ctx = AgentContext::current();
        foreach ($abilities as $ability) {
            if (! $ctx->can($ability)) {
                throw new AgentApiException(403, 'missing_ability', "This token lacks the \"{$ability}\" ability.");
            }
        }

        return $next($request);
    }
}
