<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/** Outermost layer: sets X-Request-Id (the id fromGlobals assigned) on whatever comes back. */
final class RequestId implements \Ork\Api\Kernel\Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        return $next($request)->withHeader('X-Request-Id', $request->requestId);
    }
}
