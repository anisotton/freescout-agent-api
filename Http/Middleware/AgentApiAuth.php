<?php

namespace Modules\AgentApi\Http\Middleware;

use Closure;

class AgentApiAuth
{
    public function handle($request, Closure $next)
    {
        // Garante respostas de erro em JSON (404/422/500).
        $request->headers->set('Accept', 'application/json');

        $key = (string) config('agentapi.api_key');
        $provided = (string) $request->header('X-Agent-Api-Key', '');

        if ($key === '' || $provided === '' || !hash_equals($key, $provided)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
