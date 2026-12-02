<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware as MiddlewareContract;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * IdempotencyReplay (CL-P3B, a W-00 follow-up): sits after Preconditions and before PolicyCheck. When the request carries
 * an Idempotency-Key whose COMPLETED record (same key id, actor, operation and key) has the same request hash, the stored
 * answer is replayed here, before the policy runs. A write that deleted the resource its own path names (a unit merge, a
 * delete) would otherwise answer its retry 404 or 403 from the policy instead of the stored response.
 *
 * Only that case moves forward. Claiming a new key, a record still in progress and a record with another request hash
 * are left to `Idempotency` after the policy, exactly as before, so a refused caller never opens a record and learns
 * nothing from one. The record is scoped to the key id and the actor, so another caller presenting the same key never
 * sees the stored answer. A replay mutates nothing and stops before PolicyCheck, so it writes no `request.write` audit
 * row (ruling G-07); it is counted in usage like any request.
 */
final class IdempotencyReplay implements MiddlewareContract
{
    public function __construct(private readonly Idempotency $idempotency)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        return $this->idempotency->completedReplay($request) ?? $next($request);
    }
}
