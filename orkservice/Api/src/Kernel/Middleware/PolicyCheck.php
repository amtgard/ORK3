<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware as MiddlewareContract;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Policy\PolicyEngine;

/**
 * PolicyCheck (plan 3.10 position 16). Runs the matched route's policy through the
 * PolicyEngine before Idempotency and the handler, so a refused caller never opens an
 * idempotency record. A refusal is the engine's Problem (401, 403 or 404).
 */
final class PolicyCheck implements MiddlewareContract
{
    public function __construct(private readonly PolicyEngine $engine)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $policy = $request->route['policy'] ?? null;
        if (!is_array($policy)) {
            // A route without a policy must never run: fail closed.
            throw new \LogicException('Route has no policy');
        }
        $principal = $request->principal ?? new Principal(null, 0, 'none', null, []);
        $request->policyReached = true;
        $this->engine->enforce($policy, $principal, $request);
        return $next($request);
    }
}
